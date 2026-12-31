/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { keepPreviousData, type QueryClient } from '@tanstack/solid-query'

import { getJson } from './client'
import { updateWorktime } from '../header'
import { dmyToIso } from '../lib/timeParse'

// Response shape of GET /interpretation/time (GroupByWorktimeAction):
// one record per day with booked time, `name` formatted as 'yy-mm-dd'.
export interface WorktimeRecord {
  id: null
  name: string
  day: string
  hours: number
  quota: string
  /** Expected (Soll) hours for the day, from the contract or a 5×8h default. */
  expected: number
  /** ADR-025 §7: agent (machine) hours for the day, beside the human `hours`;
   *  never summed into it. Absent on pre-ADR-025 caches. */
  agentHours?: number
}

// Response shape of GET /getHolidays (GetHolidaysAction) — row-wrapped
// ([{<rowKey>: {...}}]), `date` formatted as 'YYYY-MM-DD'.
export interface HolidayRecord {
  holiday: {
    name: string
    date: string
  }
}

export function monthTimesQuery(year: number, month: number, userId: number) {
  return {
    queryKey: ['interpretation-time', year, month, userId] as const,
    queryFn: () =>
      getJson<WorktimeRecord[]>('/interpretation/time', {
        year,
        month,
        user: userId,
        limit: 100,
      }),
  }
}

export function holidaysQuery(year: number, month: number) {
  return {
    queryKey: ['holidays', year, month] as const,
    queryFn: () => getJson<HolidayRecord[]>('/getHolidays', { year, month }),
  }
}

// Response shape of GET /getContractHours (GetContractHoursAction): the current
// user's per-weekday contract hours for the queried month, keyed hours_0 (Sunday)
// … hours_6 (Saturday) to match JS Date.getDay(). The backend already falls back
// to 8h per day when the user has no contract for that month.
export interface ContractHoursRecord {
  hours_0: number
  hours_1: number
  hours_2: number
  hours_3: number
  hours_4: number
  hours_5: number
  hours_6: number
}

export function contractHoursQuery(year: number, month: number) {
  return {
    queryKey: ['contract-hours', year, month] as const,
    queryFn: () => getJson<ContractHoursRecord>('/getContractHours', { year, month }),
  }
}

export interface NamedOption {
  id: number
  label: string
  /** Bookable flag where the source carries one (e.g. customers); undefined means
   *  "always bookable" (sources with no active concept). Drives the active-only picker. */
  active?: boolean
  /** The owning customer's id where the source carries one (projects), so a form
   *  can keep a customer/project pair consistent (#1084). */
  customer?: number
  /** Projects only: offered under every customer, so it keeps the chosen one (#1084). */
  global?: boolean
}

// Reference dropdown sources (customers/projects/users/teams/presets/ticket
// systems/activities) are row-wrapped ([{<rowKey>: {id, name}}])
// and rarely change within a session, so they share a long staleTime to avoid
// refetching on every window refocus.
const REFERENCE_STALE_TIME = 5 * 60_000

/** How old the projects and customers may be when somebody opens the ticket field:
 *  the project of a ticket comes from this list, and a sync can add a subticket to
 *  it at any time (ADR-020, #1249). */
export const TICKET_PROJECTS_MAX_AGE = 60_000

/**
 * Cache key for an entity's reference/option source. The admin grid caches the
 * same endpoint under ['admin-list', entity]; the dropdowns and relation
 * columns read from this separate ['all-<entity>'] cache, so a mutation must
 * invalidate both (see AdminCrudShell). The entity name matches the admin
 * EntityDescriptor.key, which is why a save can derive this key.
 */
export function optionSourceKey(entity: string): readonly [string] {
  return [`all-${entity}`] as const
}

type OptionRow = Record<string, { id: number; name?: string; username?: string; active?: boolean | number | string; customer?: number | string | null; global?: boolean | number | string }>

// The backend serializes `active` via a PHP (bool) cast → JSON true/false, but be
// defensive about drivers/serializers that emit 1/0 or "1"/"0": treat only the
// explicit falsy forms as inactive, everything else (incl. absent) as bookable.
/** True unless the value is an explicit "off" form (false / 0 / '0' / 'false');
 *  undefined → true ("no active concept"). Coerces the loose flags a PHP/Doctrine
 *  backend may emit so active-only filters can't be bypassed by a stringified 0. */
export function coerceActive(raw: unknown): boolean {
  return raw !== false && raw !== 0 && raw !== '0' && raw !== 'false'
}

// A flag that is off unless the backend says on (the opposite default to active).
function isTruthyFlag(raw: unknown): boolean {
  return raw === true || raw === 1 || raw === '1' || raw === 'true'
}

function optionSourceQuery(
  entity: string,
  endpoint: string,
  rowKey: string,
  nameField: 'name' | 'username' = 'name',
) {
  return () => ({
    queryKey: optionSourceKey(entity),
    queryFn: () => getJson<OptionRow[]>(endpoint),
    select: (records: OptionRow[]): NamedOption[] =>
      records
        .map((record) => record?.[rowKey])
        .filter((inner): inner is NonNullable<typeof inner> => inner != null)
        .map((inner) => ({
          id: inner.id,
          label: String(inner[nameField] ?? ''),
          active: inner.active === undefined ? undefined : coerceActive(inner.active),
          ...(inner.customer === undefined || inner.customer === null ? {} : { customer: Number(inner.customer) }),
          // Customers carry a `global` flag of their own (visible to every team),
          // so it is read only where the row names an owning customer: projects.
          ...(inner.customer === undefined || inner.customer === null ? {} : { global: isTruthyFlag(inner.global) }),
        })),
    staleTime: REFERENCE_STALE_TIME,
  })
}

export const usersQuery = optionSourceQuery('users', '/getAllUsers', 'user', 'username')
export const projectsQuery = optionSourceQuery('projects', '/getAllProjects', 'project')
export const customersQuery = optionSourceQuery('customers', '/getAllCustomers', 'customer')
export const presetsQuery = optionSourceQuery('presets', '/getAllPresets', 'preset')
export const teamsQuery = optionSourceQuery('teams', '/getAllTeams', 'team')
export const ticketSystemsQuery = optionSourceQuery('ticketsystems', '/getTicketSystems', 'ticketSystem')
export const activitiesQuery = optionSourceQuery('activities', '/getActivities', 'activity')
// The work-log grid serves every user, so it uses the open /getCustomers
// (user-scoped) rather than the ROLE_ADMIN /getAllCustomers.
export const trackingCustomersQuery = optionSourceQuery('tracking-customers', '/getCustomers', 'customer')
// The users a non-admin may filter by: the open /getUsers answers a developer
// with only themselves and other users with everyone (GetUsersAction). Its own
// cache key keeps it apart from the ROLE_ADMIN /getAllUsers source (#1073).
export const visibleUsersQuery = optionSourceQuery('visible-users', '/getUsers', 'user', 'username')

// ── Time-tracking work-log entries (the /ui/tracking grid) ───────────────────
// GET /getData/days/{days} returns row-wrapped entries; the grid
// reads the unwrapped list. duration + class are server-derived — class drives
// row styling (EntryClass: PLAIN=1, DAYBREAK=2, PAUSE=4, OVERLAP=8).
export interface TrackingEntry {
  id: number
  date: string | null
  start: string | null
  end: string | null
  user: number | null
  customer: number | null
  project: number | null
  activity: number | null
  description: string
  ticket: string
  duration: string
  durationMinutes: number
  class: number
  worklog: number | null
  extTicket: string | null
  /** ADR-025: who performed the labour — 'human' or 'agent'. Drives the row
   *  badge; a machine's wall-clock is never summed into human hours. */
  source: string
  /** ADR-025: true when a human-source figure is an agent-derived estimate a
   *  person should still review before it counts as attendance. */
  estimated: boolean
  /** ADR-031: on an agent entry the id of its human entry, on a human entry the
   *  id of its first agent entry, or null. Optional: older payloads lack it. */
  pairedEntry?: number | null
  /** ADR-031, on a human entry: whether the booking rule wrote its content. False
   *  when somebody changed it since, null when the rule never wrote it. */
  ruleOwned?: boolean | null
  /** Counts the edits of the entry (#1118); a save names it, and the server
   *  refuses the save once the entry changed since. */
  version?: number
}

interface TrackingEntryRow {
  entry: TrackingEntry
}

// The cache key prefix the work-log grid (and every save/delete/refresh) keys on;
// the per-range query appends the day count. Exported so the page invalidates and
// seeds the same key.
export const ENTRIES_KEY = 'tracking-entries'

// Refresh everything that shows worklog entries but does not observe the
// mutation: the tracking grid's entries cache and the header's imperatively
// painted day/week/month totals (#620). Never rejects — both sides handle
// their own failures — so callers can fire-and-forget it.
export async function refreshEntriesAndWorktime(queryClient: QueryClient): Promise<void> {
  await Promise.allSettled([
    queryClient.invalidateQueries({ queryKey: [ENTRIES_KEY] }),
    updateWorktime(),
  ])
}

// The /tracking/save response envelope: the persisted entry, with date as 'd/m/Y'
// and start/end as 'H:i' (already the cache row shape), so it can seed the cache
// directly. ticket/extTicket are present only when non-empty; description always.
export interface SavedEntryResult {
  result: {
    id: number
    date: string
    start: string
    end: string
    user: number
    customer: number
    project: number
    activity: number
    duration: string
    durationMinutes: number
    class: number
    version?: number
    ticket?: string
    description: string
    extTicket?: string
  }
  // Present when the entry was saved but its worklog did not reach Jira because
  // Jira refused the user's token (#911): where to (re)connect each system.
  jiraAuthorization?: JiraAuthorizationNotice[]
  // Present when the entry was saved but a ticket system did not take a worklog for
  // another reason than the user's token, or did not delete one (#1251).
  worklogNotBooked?: WorklogNotBooked[]
}

export interface WorklogNotBooked {
  // The entry whose worklog it is: for a saved agent session, its human entry.
  entryId: number
  // 'ticket_not_found': the ticket system has no such ticket, or hides it from the user.
  // 'failed': it refused the request or gave no usable answer.
  // 'parked': the worklog there is not as TimeTracker left it, so the save did not write it.
  // 'ticket_kept': the save removed the ticket, which is back, as its worklog was not deleted.
  // 'worklog_left': the save removed the ticket, and TimeTracker cannot delete its worklog.
  reason: 'ticket_not_found' | 'failed' | 'parked' | 'ticket_kept' | 'worklog_left'
  ticket: string
  // Null and empty when nothing names the ticket system of a 'worklog_left'.
  ticketSystemId: number | null
  ticketSystemName: string
}

export interface JiraAuthorizationNotice {
  ticketSystemId: number
  ticketSystemName: string
  // Same-origin route that starts the authorization and redirects to Jira.
  url: string
}

// Build a cache row from a save response. A created entry must land in entries.data
// the instant its save returns 200 — not on a follow-up refetch — so it survives a
// session-expiry (issue #408) or any other error on that refetch.
function savedEntryToRow(saved: SavedEntryResult['result'], previous?: TrackingEntry): TrackingEntryRow {
  return {
    entry: {
      // Row fields the save response does not return stay as cached; everything set
      // below overrides them. Today every TrackingEntry field is set below, so this
      // only matters for fields added to the list payload later (e.g. a pair link):
      // they keep their cached value until the reconciling refetch.
      ...previous,
      id: saved.id,
      date: saved.date,
      start: saved.start,
      end: saved.end,
      user: saved.user,
      customer: saved.customer,
      project: saved.project,
      activity: saved.activity,
      description: saved.description ?? '',
      ticket: saved.ticket ?? '',
      duration: saved.duration,
      durationMinutes: saved.durationMinutes,
      class: saved.class,
      version: saved.version,
      worklog: null,
      extTicket: saved.extTicket ?? null,
      // ADR-025 §4: a web-UI (session) save is a human self-log and never marks
      // an entry estimated — except that editing an existing agent entry leaves its
      // attribution untouched on the server, so the cached row keeps it too.
      source: previous?.source === 'agent' ? 'agent' : 'human',
      estimated: previous?.source === 'agent' ? previous.estimated : false,
    },
  }
}

// Upsert a just-saved entry into every cached entries range (keyed by ENTRIES_KEY)
// so the grid shows it immediately and keeps it even if the reconciling refetch
// fails. The save response is authoritative for the saved row; neighbour rows
// (re-classed server-side) are reconciled by the follow-up invalidate, but losing
// that refetch must never drop the user's just-saved work. Returns the entry as the
// grid lists it, so a caller can follow the saved row without the refetch.
export function upsertSavedEntry(queryClient: QueryClient, saved: SavedEntryResult['result']): TrackingEntry {
  // Look the previous row up across every cached range first: an edit can move an
  // entry into a range that has not cached it yet.
  const previous = queryClient
    .getQueriesData<TrackingEntryRow[]>({ queryKey: [ENTRIES_KEY] })
    .flatMap(([, rows]) => rows ?? [])
    .find((candidate) => candidate?.entry?.id === saved.id)?.entry
  const row = savedEntryToRow(saved, previous)
  queryClient.setQueriesData<TrackingEntryRow[]>({ queryKey: [ENTRIES_KEY] }, (existing) => {
    if (existing === undefined) {
      return existing
    }
    const without = existing.filter((candidate) => candidate?.entry?.id !== saved.id)

    return [...without, row]
  })

  return row.entry
}

// The ids of all entries that an answer of POST /tracking/delete names as removed:
// a human entry takes its agent sessions along (ADR-031).
export function deletedEntryIds(answer: string): number[] {
  try {
    return (JSON.parse(answer) as { deleted?: number[] }).deleted ?? []
  } catch {
    return []
  }
}

// A chronological sort key from the row format: date is 'd/m/Y', so reorder it
// to 'Y-m-d' (lexically = chronological) and append start ('H:i') as the
// tiebreaker. A blank/non-matching date sorts to the end of its direction.
function entrySortKey(entry: TrackingEntry): string {
  const iso = dmyToIso(entry.date ?? '') ?? (entry.date ?? '')

  return `${iso} ${entry.start ?? ''}`
}

export function trackingEntriesQuery(days: number) {
  return {
    queryKey: ['tracking-entries', days] as const,
    queryFn: () => getJson<TrackingEntryRow[]>(`/getData/days/${days}`),
    // Newest entry first. The backend (getEntriesByUser) returns day/start
    // ASCending (the export shares that order), so the grid
    // sorts client-side instead — which also makes [0] the latest entry, as
    // Add (suggest-start) / Prolong-last / Continue all assume.
    select: (rows: TrackingEntryRow[]): TrackingEntry[] =>
      rows
        .map((row) => row?.entry)
        .filter((entry): entry is TrackingEntry => entry != null)
        .sort((a, b) => {
          const ka = entrySortKey(a)
          const kb = entrySortKey(b)
          if (ka !== kb) {
            return ka < kb ? 1 : -1
          }

          // Same date+start: order by id descending so [0] is deterministically
          // the most recently created entry — the one "latest" (suggest-start,
          // Prolong-last, Continue, the Prolong icon's latest-only gate) means.
          return Number(b.id ?? 0) - Number(a.id ?? 0)
        }),
    // Keep the current rows visible while switching the days range (no flicker).
    placeholderData: keepPreviousData,
  }
}

// Projects with the fields the work-log grid needs beyond {id,label}: the
// customer (for cascading the project dropdown) and jiraId (for ticket→project
// mapping). Open to all users (/getAllProjects is IS_AUTHENTICATED_FULLY).
export interface TrackingProject {
  id: number
  name: string
  customer: number
  // Offered under every customer: picking it keeps the entry's customer (#1084).
  global: boolean
  active: boolean
  jiraId: string
  ticketSystem: number
  // Comma-separated Jira sub-issue keys synced from the ticket system; an exact
  // match here maps a ticket to this project even when its prefix isn't in jiraId.
  subtickets: string
  // ISO day of the CURRENT user's most recent booking on this project, '' when
  // they never booked on it. Breaks the tie when a ticket prefix matches several
  // active projects (#687).
  lastBookedByUser: string
}

export function trackingProjectsQuery() {
  return {
    queryKey: ['tracking-projects'] as const,
    queryFn: () => getJson<{ project?: Record<string, unknown> }[]>('/getAllProjects'),
    select: (rows: { project?: Record<string, unknown> }[]): TrackingProject[] =>
      rows
        .map((row) => row?.project)
        .filter((project): project is Record<string, unknown> => project != null)
        .map((project) => ({
          id: Number(project.id ?? 0),
          name: String(project.name ?? ''),
          customer: Number(project.customer ?? 0),
          global: isTruthyFlag(project.global),
          // Default to bookable unless the backend explicitly says inactive.
          active: coerceActive(project.active),
          jiraId: String(project.jiraId ?? project.jira_id ?? ''),
          ticketSystem: Number(project.ticket_system ?? project.ticketSystem ?? 0),
          subtickets: String(project.subtickets ?? ''),
          lastBookedByUser: String(project.last_booked_by_user ?? project.lastBookedByUser ?? ''),
        })),
    staleTime: REFERENCE_STALE_TIME,
  }
}

// Ticket systems with their URL pattern (a "%s" placeholder), for linking a
// ticket to its system. /getTicketSystems is ROLE_ADMIN, so only admins load it.
export interface TrackingTicketSystem {
  id: number
  ticketUrl: string
}

export function trackingTicketSystemsQuery() {
  return {
    queryKey: ['tracking-ticketsystems'] as const,
    queryFn: () => getJson<{ ticketSystem?: Record<string, unknown> }[]>('/getTicketSystems'),
    select: (rows: { ticketSystem?: Record<string, unknown> }[]): TrackingTicketSystem[] =>
      rows
        .map((row) => row?.ticketSystem)
        .filter((system): system is Record<string, unknown> => system != null)
        .map((system) => ({
          id: Number(system.id ?? 0),
          ticketUrl: String(system.ticketUrl ?? system.ticketurl ?? ''),
        })),
    staleTime: REFERENCE_STALE_TIME,
  }
}

/** Summary scope row from GET /api/v2/entries/{id}/summary (minutes for total/own/estimation). */
export interface SummaryScope {
  scope: string
  name: string
  entries: number
  total: number
  own: number
  estimation: number
}

/** Full response of GET /api/v2/entries/{id}/summary (ADR-022). */
export interface EntrySummaryResponse {
  customer: SummaryScope
  project: SummaryScope
  activity: SummaryScope
  ticket: SummaryScope
  estimate: {
    estimation: number
    booked_total: number
    percent: number | null
    status: 'none' | 'ok' | 'near' | 'over'
  }
  warnings: string[]
}

/** Shared filter shape for every interpretation view. */
export interface InterpretationFilters {
  datestart: string
  dateend: string
  customer: number
  project: number
  team: number
  user: number
  activity: number
  ticket: string
  description: string
}

/** A grouped-effort row: name + hours, with a preformatted quota string. */
export interface GroupRow {
  id: number | null
  name: string
  hours: number
  quota: string
  /** ADR-025 §7: agent (machine) hours, sliced out beside the human hours and
   *  never folded into the `hours` total. Absent on pre-ADR-025 caches. */
  agentHours?: number
}

export type InterpretationGroup = 'customer' | 'project' | 'ticket' | 'activity' | 'user'

// The backend only accepts a query when at least one real filter dimension is
// set (customer/project/team/user/activity/ticket/description); otherwise it
// answers 406. Mirror that so we don't fire requests that can only fail.
export function hasInterpretationCriteria(filters: InterpretationFilters): boolean {
  return (
    filters.customer > 0 ||
    filters.project > 0 ||
    filters.team > 0 ||
    filters.user > 0 ||
    filters.activity > 0 ||
    filters.ticket.trim() !== '' ||
    filters.description.trim() !== ''
  )
}

function filterParams(filters: InterpretationFilters): Record<string, string | number> {
  const params: Record<string, string | number> = {}
  if (filters.datestart) params.datestart = filters.datestart
  if (filters.dateend) params.dateend = filters.dateend
  if (filters.customer > 0) params.customer = filters.customer
  if (filters.project > 0) params.project = filters.project
  if (filters.team > 0) params.team = filters.team
  if (filters.user > 0) params.user = filters.user
  if (filters.activity > 0) params.activity = filters.activity
  if (filters.ticket.trim() !== '') params.ticket = filters.ticket.trim()
  if (filters.description.trim() !== '') params.description = filters.description.trim()

  return params
}

export function groupQuery(group: InterpretationGroup, filters: InterpretationFilters) {
  // Key on the normalized request (filterParams drops zero/empty/irrelevant
  // fields) so filter changes that don't alter the actual request reuse the
  // cache instead of refetching all seven interpretation queries.
  const params = filterParams(filters)

  return {
    queryKey: ['interpretation', group, params] as const,
    queryFn: () => getJson<GroupRow[]>(`/interpretation/${group}`, params),
    enabled: hasInterpretationCriteria(filters),
  }
}

export function timeSeriesQuery(filters: InterpretationFilters) {
  const params = filterParams(filters)

  return {
    queryKey: ['interpretation', 'time', params] as const,
    queryFn: () => getJson<WorktimeRecord[]>('/interpretation/time', params),
    enabled: hasInterpretationCriteria(filters),
  }
}

export interface EntryRecord {
  entry: {
    id: number
    date: string | null
    start: string | null
    end: string | null
    customer: number | null
    project: number | null
    activity: number | null
    description: string
    ticket: string
    duration: string
    quota: string
    /** ADR-025: labour source ('human' | 'agent') and whether the figure is an
     *  agent-derived estimate — both drive the row badge. */
    source: string
    estimated: boolean
  }
}

export function lastEntriesQuery(filters: InterpretationFilters) {
  const params = filterParams(filters)

  return {
    queryKey: ['interpretation', 'entries', params] as const,
    queryFn: () => getJson<EntryRecord[]>('/interpretation/entries', params),
    enabled: hasInterpretationCriteria(filters),
    // Keep the previous rows visible while a filter change refetches, so the
    // grid stays mounted (its keyboard state/focus survive) instead of being
    // unmounted by the loading branch.
    placeholderData: keepPreviousData,
  }
}
