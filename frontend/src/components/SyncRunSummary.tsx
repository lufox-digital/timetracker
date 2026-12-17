/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { For, Match, Show, Switch } from 'solid-js'

import type { SyncRun, SyncRunItem } from '../api/worklogSync'
import { appConfig } from '../config'
import { formatUserDate } from '../lib/dateFormat'
import { m } from '../paraglide/messages.js'

// Status value → localized badge label. Unknown statuses fall back to the raw
// value so a future backend status still renders (paired with its is-<status>
// class), never a blank badge.
const statusLabels: Record<string, () => string> = {
  running: m.worklogsync_status_running,
  partial: m.worklogsync_status_partial,
  completed: m.worklogsync_status_completed,
  completed_with_errors: m.worklogsync_status_completed_with_errors,
  failed: m.worklogsync_status_failed,
}

// Counter key → localized row label. The backend emits many counter keys
// (created, conflicts, orphaned, …); the ones that say what a run did or what
// failed are humanized here and everything else falls back to its raw key.
const counterLabels: Record<string, () => string> = {
  created: m.worklogsync_created,
  would_create: m.worklogsync_would_create,
  updated: m.worklogsync_updated,
  would_update: m.worklogsync_would_update,
  in_sync: m.worklogsync_in_sync,
  deleted: m.worklogsync_deleted,
  conflicts: m.worklogsync_conflicts,
  already_linked: m.worklogsync_already_linked,
  pushed: m.worklogsync_pushed,
  remapped: m.worklogsync_remapped,
  would_remap: m.worklogsync_would_remap,
  pulled: m.worklogsync_pulled,
  errors: m.worklogsync_errors,
}

// The app's own reasons, stored in English by the backend, in the user's language.
// A prefix reason keeps the remote system's text after it; anything else (Jira's
// or Personio's own message) is shown as it came (#1095).
// Reasons built with run-specific values (unlinked entry ids, auto-created
// projects, reconciliation decisions) are not mapped and stay as stored.
const exactReasons: Record<string, () => string> = {
  'worklog crosses midnight; import manually': m.worklogsync_reason_crosses_midnight,
  'worklog crosses midnight': m.worklogsync_reason_crosses_midnight,
  'worklog has no author identity': m.worklogsync_reason_no_author,
  'push skipped: entry has no pushable ticket or is agent walltime': m.worklogsync_reason_push_skipped,
  'agent walltime is booked as a Jira worklog (ADR-025 §7); remove the worklog in Jira': m.worklogsync_reason_agent_walltime,
  'push lease lost: remote changed since base; parked as conflict': m.worklogsync_reason_lease_lost,
  'remote worklog missing during push; parked as orphaned': m.worklogsync_reason_remote_missing,
  'entry linked to another worklog during the push; compared again on the next run': m.worklogsync_reason_linked_elsewhere,
  'both sides changed the same field(s); parked': m.worklogsync_reason_both_changed,
  'remote worklog absent; local entry modified — parked': m.worklogsync_reason_remote_absent_modified,
  'remote worklog absent; local entry removed': m.worklogsync_reason_remote_absent_removed,
  'held back from import: may be the move of an entry whose own worklog could not be verified in this run':
    m.worklogsync_reason_held_back,
  'issue search hit its result cap; remaining changes are picked up by the next run': m.worklogsync_reason_search_cap_sync,
  'issue search hit its result cap; report may be incomplete': m.worklogsync_reason_search_cap_verify,
  'issue search hit the pagination safety cap; import may be incomplete — narrow the date range and re-run':
    m.worklogsync_reason_search_cap_import,
  'entry has no linked Jira worklog': m.worklogsync_reason_never_synced,
  'absence entries modified locally; not rebuilt': m.worklogsync_reason_absence_modified,
  'cancelled absence has locally-modified entries; not removed': m.worklogsync_reason_absence_cancelled,
  'Jira worklog has no matching entry (import candidate)': m.worklogsync_reason_import_candidate,
  'Jira worklog has no matching entry; this run could not tell an import candidate from the move of an entry it failed to verify':
    m.worklogsync_reason_import_candidate_unclear,
  'Jira worklog has no matching entry; no default import activity configured': m.worklogsync_reason_no_import_activity,
  // Reconciliation decisions, stored as the reason of verify and sync report items.
  'local changed since base': m.worklogsync_reason_local_changed,
  'remote changed since base': m.worklogsync_reason_remote_changed,
  'both dirty on disjoint fields': m.worklogsync_reason_changed_different_fields,
  'both sides changed the same field(s)': m.worklogsync_reason_changed_same_field,
  'differs but no base to attribute the change': m.worklogsync_reason_no_base,
  'linked remote worklog not found': m.worklogsync_reason_linked_worklog_not_found,
  // A pull that lost the version check (EntryPullApplier), after 'pull failed: ' or
  // 'merge pull failed: '.
  'the entry was changed or held by another write in TimeTracker since it was read; it keeps its stored state, and the next run compares it with Jira again':
    m.worklogsync_reason_changed_during_pull,
}
const prefixReasons: [string, (detail: string) => string][] = [
  ['worklog fetch failed: ', (detail) => m.worklogsync_reason_fetch_failed({ detail })],
  ['merge pull failed: ', (detail) => m.worklogsync_reason_pull_failed({ detail })],
  ['pull failed: ', (detail) => m.worklogsync_reason_pull_failed({ detail })],
  ['relink issue move failed: ', (detail) => m.worklogsync_reason_move_failed({ detail })],
  ['relink failed: ', (detail) => m.worklogsync_reason_relink_failed({ detail })],
  ['worklog left in Jira, remove it there: ', (detail) => m.worklogsync_reason_worklog_left({ detail })],
  ['internal ticket remap failed: ', (detail) => m.worklogsync_reason_remap_failed({ detail })],
  ['auto-import proposal derivation failed: ', (detail) => m.worklogsync_reason_derivation_failed({ detail })],
  ['change refused by Personio; not modified: ', (detail) => m.worklogsync_reason_personio_refused({ detail })],
  ['Personio already holds attendance; day not exported: ', (detail) => m.worklogsync_reason_personio_held({ detail })],
  ['period no longer exists in Personio; exported again by the next run: ', (detail) => m.worklogsync_reason_personio_gone({ detail })],
  ['no TT activity for Personio absence type: ', (detail) => m.worklogsync_reason_no_absence_activity({ detail })],
]

export function reasonText(reason: string): string {
  // Own keys only: a reason holds remote text, and an inherited name such as
  // "__proto__" or "constructor" must not be taken for one of the app's reasons.
  const exact = Object.hasOwn(exactReasons, reason) ? exactReasons[reason] : undefined
  if (exact) {
    return exact()
  }
  for (const [prefix, render] of prefixReasons) {
    if (reason.startsWith(prefix)) {
      // The detail is the remote system's text or another of the app's reasons.
      return render(reasonText(reason.slice(prefix.length)))
    }
  }

  return reason
}

/**
 * Whether a run stopped on a missing Jira authorization. The run records only that
 * fact, not the authorize URL: for Jira Cloud that is Atlassian's page with an OAuth
 * state signed for the user. The user connects through TimeTracker's connect page.
 */
function needsJiraAuthorization(item: SyncRunItem): boolean {
  return item.payload?.jira_authorization_required === true
}

// The cause of a stopped run: its last error, when that names no ticket, entry or
// worklog, as the run's own catch records it. It is a sentence, not a row of the
// failed items; earlier errors of the run stay rows.
function runError(run: SyncRun): SyncRunItem | null {
  if (run.status !== 'failed') {
    return null
  }
  const last = (run.items ?? []).findLast((item) => item.kind === 'error')

  return last?.issue_key === null && last.entry_id === null && last.remote_worklog_id === null ? last : null
}

// What the user can do after a run that did not fully go through (#1095). A
// re-run does not create again what a run already transferred or imported: a
// pushed entry keeps its worklog id, an imported worklog counts as already_linked.
function nextStep(run: SyncRun): string | null {
  if (run.status === 'failed') {
    return m.worklogsync_next_step_failed()
  }
  if (run.status !== 'completed_with_errors') {
    return null
  }
  if (run.type === 'import') {
    return run.scope.dry_run === true ? m.worklogsync_next_step_preview() : m.worklogsync_next_step_import()
  }

  return m.worklogsync_next_step_run()
}

function labelFor(map: Record<string, () => string>, key: string): string {
  return (map[key] ?? (() => key))()
}

/** A counter key as the user reads it; unknown keys stay raw. */
export const counterLabel = (key: string): string => labelFor(counterLabels, key)

/**
 * Shared read-only presentation of one sync run: a status badge (unless the caller
 * shows its own headline), a counters table of what was done, why a failed run
 * stopped, the failed items (date, ticket, reason) with the next step, and the
 * remaining provenance items. Reused by the self-service import and the admin sync
 * area (trigger result and detail).
 */
export function SyncRunSummary(props: { run: SyncRun; showStatus?: boolean }) {
  const counters = (): [string, number][] => Object.entries(props.run.counters)
  const items = (): SyncRunItem[] => props.run.items ?? []
  const stopped = (): SyncRunItem | null => runError(props.run)
  const failedItems = (): SyncRunItem[] => items().filter((item) => item.kind === 'error' && item !== stopped())
  const otherItems = (): SyncRunItem[] => items().filter((item) => item.kind !== 'error')
  const unauthorized = (): boolean => {
    const item = stopped()

    return item !== null && needsJiraAuthorization(item)
  }
  // The run used the token of the user who triggered it: only that user can connect it.
  const connectPath = (): string | null =>
    unauthorized() && props.run.ticket_system_id !== null && props.run.triggered_by === appConfig().userName
      ? `/jira/connect/${props.run.ticket_system_id}`
      : null

  return (
    <div class="sync-run-summary">
      <Show when={props.showStatus !== false}>
        <p class="sync-status-row">
          <span class="visually-hidden">{m.worklogsync_run_status()}</span>{' '}
          <span class={`sync-status is-${props.run.status}`}>{labelFor(statusLabels, props.run.status)}</span>
        </p>
      </Show>

      <Show
        when={counters().length > 0}
        fallback={
          <Show when={items().length === 0}>
            <p class="sync-counters-empty" aria-hidden="true">—</p>
          </Show>
        }
      >
        <table class="sync-counters">
          <tbody>
            <For each={counters()}>
              {([key, value]) => (
                <tr>
                  <th scope="row">{counterLabel(key)}</th>
                  <td class="numeric">{value}</td>
                </tr>
              )}
            </For>
          </tbody>
        </table>
      </Show>

      <Show when={stopped()}>
        {(item) => (
          <p class="sync-run-error">
            {m.worklogsync_run_aborted({
              reason: unauthorized()
                ? m.worklogsync_reason_unauthorized({ user: props.run.triggered_by ?? '—' })
                : reasonText(item().reason),
            })}
          </p>
        )}
      </Show>

      <Show when={failedItems().length > 0}>
        <table class="data-table sync-failed">
          <caption>{m.worklogsync_failed_caption()}</caption>
          <thead>
            <tr>
              <th scope="col">{m.worklogsync_failed_day()}</th>
              <th scope="col">{m.worklogsync_failed_ticket()}</th>
              <th scope="col">{m.worklogsync_failed_reason()}</th>
            </tr>
          </thead>
          <tbody>
            <For each={failedItems()}>
              {(item) => (
                <tr>
                  <td>{item.day === null ? '—' : formatUserDate(item.day)}</td>
                  <td>{item.issue_key ?? '—'}</td>
                  <td>{reasonText(item.reason)}</td>
                </tr>
              )}
            </For>
          </tbody>
        </table>
      </Show>

      <Switch fallback={<Show when={nextStep(props.run)}>{(text) => <p class="sync-next-step">{text()}</p>}</Show>}>
        <Match when={connectPath()}>
          {(path) => (
            <p class="sync-next-step">
              {m.worklogsync_next_step_connect()} <a href={path()}>{m.worklogsync_connect_jira()}</a>
            </p>
          )}
        </Match>
        <Match when={unauthorized()}>
          <p class="sync-next-step">{m.worklogsync_next_step_connect_other({ user: props.run.triggered_by ?? '—' })}</p>
        </Match>
      </Switch>

      <Show when={otherItems().length > 0}>
        <ul class="sync-items">
          <For each={otherItems()}>
            {(item) => (
              <li class="sync-item">
                <span class={`sync-item-kind is-${item.kind}`}>{item.kind}</span>
                <Show when={item.issue_key}>
                  <span class="sync-item-issue">{item.issue_key}</span>
                </Show>
                <span class="sync-item-reason">{reasonText(item.reason)}</span>
              </li>
            )}
          </For>
        </ul>
      </Show>
    </div>
  )
}
