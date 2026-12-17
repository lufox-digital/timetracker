/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { m } from '../paraglide/messages.js'
import { PERSONIO_MATCH_KEY, PROJECT_IMPORT_KEY, STATUS_KEY, WORKLOG_SYNC_KEY } from './pages'

// How the records of the Administration area depend on each other. This file is
// the one source for the Relationships page, the popover on every master-data
// page and two tables in docs/ontology.md. relations.test.ts compares the delete
// rules with the foreign keys in sql/full.sql.

/** Everything a relation can point to. `page` is the admin page that manages it. */
export const CONCEPTS = {
  customers: { label: m.admin_e_customers, page: 'customers' },
  projects: { label: m.admin_e_projects, page: 'projects' },
  users: { label: m.admin_e_users, page: 'users' },
  teams: { label: m.admin_e_teams, page: 'teams' },
  holidays: { label: m.admin_e_holidays, page: 'holidays' },
  presets: { label: m.admin_e_presets, page: 'presets' },
  ticketsystems: { label: m.admin_e_ticketsystems, page: 'ticketsystems' },
  personio: { label: m.admin_e_personio, page: 'personio' },
  activities: { label: m.admin_e_activities, page: 'activities' },
  contracts: { label: m.admin_e_contracts, page: 'contracts' },
  entries: { label: m.relations_c_entries },
  ledTeams: { label: m.relations_c_led_teams, page: 'teams' },
  ledProjects: { label: m.relations_c_led_projects, page: 'projects' },
  internalJiraProjects: { label: m.relations_c_internal_jira_projects, page: 'projects' },
  absenceProject: { label: m.relations_c_absence_project, page: 'personio' },
  defaultImportActivity: { label: m.relations_c_default_import_activity, page: 'ticketsystems' },
  memberships: { label: m.relations_c_memberships },
  customerAssignments: { label: m.relations_c_customer_assignments },
  entryPeople: { label: m.relations_c_entry_people },
  pairedEntry: { label: m.relations_c_paired_entry },
  targetHours: { label: m.relations_c_target_hours },
  bulkEntry: { label: m.extras_title },
  personioSync: { label: m.relations_c_personio_sync },
  personioRecords: { label: m.relations_c_personio_records },
  jiraWorklogs: { label: m.relations_c_jira_worklogs },
  jiraConnections: { label: m.relations_c_jira_connections },
  apiTokens: { label: m.relations_c_api_tokens },
  passkeys: { label: m.relations_c_passkeys },
  syncRuns: { label: m.relations_c_sync_runs },
  syncRunItems: { label: m.relations_c_sync_run_items },
  syncState: { label: m.relations_c_sync_state },
  createAttempts: { label: m.relations_c_create_attempts },
  ticketRows: { label: m.relations_c_ticket_rows },
} as const satisfies Record<string, { label: () => string; page?: string }>

export type Concept = keyof typeof CONCEPTS

export const conceptLabel = (concept: Concept): string => CONCEPTS[concept].label()

/** The admin page that manages the concept, if there is one. */
export const conceptPage = (concept: Concept): string | undefined => {
  const entry = CONCEPTS[concept]

  return 'page' in entry ? entry.page : undefined
}

export interface PageRelations {
  title: () => string
  /** What must exist first. */
  needs: Concept[]
  /** What changes elsewhere when a record is edited. */
  affects: Concept[]
  note?: () => string
}

/** Every admin page except the Relationships page itself, master data first. */
export const PAGE_RELATIONS = new Map<string, PageRelations>([
  ['customers', { title: m.admin_e_customers, needs: ['teams'], affects: ['projects', 'presets', 'entries'], note: m.relations_note_customers }],
  ['projects', { title: m.admin_e_projects, needs: ['customers', 'ticketsystems', 'users'], affects: ['presets', 'entries', 'jiraWorklogs', 'personio'], note: m.relations_note_projects }],
  ['users', { title: m.admin_e_users, needs: ['teams'], affects: ['teams', 'projects', 'contracts', 'entries', 'jiraConnections'], note: m.relations_note_users }],
  ['teams', { title: m.admin_e_teams, needs: ['users'], affects: ['users', 'customers'], note: m.relations_note_teams }],
  ['holidays', { title: m.admin_e_holidays, needs: [], affects: ['targetHours', 'bulkEntry'] }],
  ['presets', { title: m.admin_e_presets, needs: ['customers', 'projects', 'activities'], affects: ['bulkEntry'], note: m.relations_note_presets }],
  ['ticketsystems', { title: m.admin_e_ticketsystems, needs: [], affects: ['projects', 'jiraConnections', 'syncRuns', 'syncState'] }],
  ['personio', { title: m.admin_e_personio, needs: ['projects'], affects: ['personioSync'], note: m.relations_note_personio }],
  ['activities', { title: m.admin_e_activities, needs: [], affects: ['entries', 'presets', 'defaultImportActivity', 'personioSync'], note: m.relations_note_activities }],
  ['contracts', { title: m.admin_e_contracts, needs: ['users'], affects: ['targetHours', 'bulkEntry', 'personioSync'], note: m.relations_note_contracts }],
  [STATUS_KEY, { title: m.admin_status, needs: [], affects: [] }],
  [WORKLOG_SYNC_KEY, { title: m.worklogsync_admin_title, needs: ['ticketsystems', 'jiraConnections'], affects: ['entries', 'jiraWorklogs'] }],
  [PROJECT_IMPORT_KEY, { title: m.projectimport_admin_title, needs: ['ticketsystems', 'jiraConnections'], affects: ['projects', 'customers'], note: m.relations_note_project_import }],
  [PERSONIO_MATCH_KEY, { title: m.personiomatch_admin_title, needs: ['personio'], affects: ['users'] }],
])

/** A workable order for a new installation. Users and teams need each other: the
 *  first administrator exists before the first team (docs/ontology.md). */
export const SETUP_ORDER: Concept[] = [
  'ticketsystems', 'activities', 'teams', 'users', 'customers', 'projects', 'contracts', 'holidays', 'presets', 'personio',
]

/**
 * What decides the outcome of a delete for one relation:
 *  - `fk`: the foreign key in sql/full.sql (RESTRICT blocks, CASCADE removes,
 *    SET NULL empties);
 *  - `orm`: Doctrine deletes the join-table rows itself before the foreign key
 *    could refuse, because the owning side is on the other entity;
 *  - `app`: application code, whatever the schema says;
 *  - `none`: a link by value without a foreign key, so the row stays behind.
 */
export type RuleSource = 'fk' | 'orm' | 'app' | 'none'

export interface DeleteRule {
  concept: Concept
  source: RuleSource
  /** The referencing columns as `table.column`. */
  columns: string[]
}

export interface DeleteRules {
  /** The deleted record's table. */
  table: string
  blockedBy: DeleteRule[]
  removed: DeleteRule[]
  emptied: DeleteRule[]
  left: DeleteRule[]
}

/** The outcomes of a delete, in display order, with their labels. */
export const DELETE_OUTCOMES: { key: Exclude<keyof DeleteRules, 'table'>; label: () => string }[] = [
  { key: 'blockedBy', label: m.relations_blocked_by },
  { key: 'removed', label: m.relations_removed },
  { key: 'emptied', label: m.relations_emptied },
  { key: 'left', label: m.relations_left },
]

const rule = (source: RuleSource) => (concept: Concept, ...columns: string[]): DeleteRule => ({ concept, source, columns })
const fk = rule('fk')
const orm = rule('orm')
const app = rule('app')
const none = rule('none')

export const DELETE_RULES = new Map<Concept, DeleteRules>([
  ['customers', {
    table: 'customers',
    blockedBy: [fk('projects', 'projects.customer_id'), fk('entries', 'entries.customer_id'), fk('presets', 'presets.customer_id')],
    removed: [fk('customerAssignments', 'teams_customers.customer_id')],
    emptied: [],
    left: [],
  }],
  ['projects', {
    table: 'projects',
    blockedBy: [fk('entries', 'entries.project_id'), fk('presets', 'presets.project_id')],
    removed: [],
    emptied: [fk('absenceProject', 'personio_configs.absence_project_id')],
    left: [],
  }],
  ['users', {
    table: 'users',
    blockedBy: [
      fk('entries', 'entries.user_id'),
      fk('ledTeams', 'teams.lead_user_id'),
      fk('ledProjects', 'projects.project_lead_id', 'projects.technical_lead_id'),
    ],
    removed: [
      fk('memberships', 'teams_users.user_id'),
      fk('jiraConnections', 'users_ticket_systems.user_id'),
      fk('apiTokens', 'api_tokens.user_id'),
      fk('syncRuns', 'sync_runs.triggered_by_id'),
      fk('personioRecords', 'personio_attendance_export.user_id', 'personio_absence_import.user_id'),
    ],
    emptied: [
      fk('entryPeople', 'entries.logged_by_id', 'entries.responsible_user_id'),
      fk('createAttempts', 'worklog_create_attempts.sent_by_user_id', 'worklog_create_attempts.author_user_id'),
    ],
    left: [none('contracts', 'contracts.user_id'), none('passkeys', 'webauthn_credentials.user_handle')],
  }],
  ['teams', {
    table: 'teams',
    blockedBy: [],
    removed: [orm('memberships', 'teams_users.team_id'), orm('customerAssignments', 'teams_customers.team_id')],
    emptied: [],
    left: [],
  }],
  ['activities', {
    table: 'activities',
    blockedBy: [fk('entries', 'entries.activity_id'), fk('presets', 'presets.activity_id')],
    removed: [],
    emptied: [fk('defaultImportActivity', 'ticket_systems.sync_default_activity_id')],
    left: [],
  }],
  ['ticketsystems', {
    table: 'ticket_systems',
    blockedBy: [fk('projects', 'projects.ticket_system'), fk('ticketRows', 'tickets.ticket_system_id')],
    removed: [
      fk('jiraConnections', 'users_ticket_systems.ticket_system_id'),
      fk('syncRuns', 'sync_runs.ticket_system_id'),
      fk('syncState', 'worklog_sync_state.ticket_system_id'),
      fk('createAttempts', 'worklog_create_attempts.ticket_system_id'),
    ],
    emptied: [],
    left: [none('internalJiraProjects', 'projects.internal_jira_ticket_system')],
  }],
  ['holidays', { table: 'holidays', blockedBy: [], removed: [], emptied: [], left: [] }],
  ['presets', { table: 'presets', blockedBy: [], removed: [], emptied: [], left: [] }],
  ['personio', { table: 'personio_configs', blockedBy: [], removed: [], emptied: [], left: [] }],
  ['contracts', { table: 'contracts', blockedBy: [], removed: [], emptied: [], left: [] }],
  ['entries', {
    table: 'entries',
    blockedBy: [],
    removed: [
      app('pairedEntry', 'entries.paired_entry_id'),
      fk('syncState', 'worklog_sync_state.entry_id'),
      app('jiraWorklogs', 'entries.worklog_id'),
    ],
    emptied: [fk('syncRunItems', 'sync_run_items.entry_id')],
    left: [none('createAttempts', 'worklog_create_attempts.entry_ref'), none('personioRecords', 'personio_absence_import.entry_ids')],
  }],
])
