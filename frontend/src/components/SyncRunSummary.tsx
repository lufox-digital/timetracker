/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { For, Show } from 'solid-js'

import type { SyncRun, SyncRunItem } from '../api/worklogSync'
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
  pulled: m.worklogsync_pulled,
  errors: m.worklogsync_errors,
}

// The app's own reasons, stored in English by the backend, in the user's language.
// A prefix reason keeps the remote system's text after it; anything else (Jira's
// or Personio's own message) is shown as it came (#1095).
const exactReasons: Record<string, () => string> = {
  'worklog crosses midnight; import manually': m.worklogsync_reason_crosses_midnight,
  'worklog has no author identity': m.worklogsync_reason_no_author,
  'push skipped: entry has no pushable ticket or is agent walltime': m.worklogsync_reason_push_skipped,
}
const prefixReasons: [string, (detail: string) => string][] = [
  ['worklog fetch failed: ', (detail) => m.worklogsync_reason_fetch_failed({ detail })],
  ['merge pull failed: ', (detail) => m.worklogsync_reason_pull_failed({ detail })],
  ['pull failed: ', (detail) => m.worklogsync_reason_pull_failed({ detail })],
  ['relink issue move failed: ', (detail) => m.worklogsync_reason_move_failed({ detail })],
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
      return render(reason.slice(prefix.length))
    }
  }

  return reason
}

/** The connect URL a run that stopped on a missing Jira authorization carries; only http(s). */
function authorizeUrl(item: SyncRunItem): string | null {
  const url = item.payload?.authorize_url

  return typeof url === 'string' && /^https?:\/\//i.test(url) ? url : null
}

// An error about the whole run (no ticket, entry or worklog), as the run's own catch
// records it when the run stops. It is a sentence, not a row of the failed items.
const isRunLevel = (item: SyncRunItem): boolean =>
  item.kind === 'error' && item.issue_key === null && item.entry_id === null && item.remote_worklog_id === null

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
  const runErrors = (): SyncRunItem[] => (props.run.status === 'failed' ? items().filter(isRunLevel) : [])
  const failedItems = (): SyncRunItem[] => items().filter((item) => item.kind === 'error' && !runErrors().includes(item))
  const otherItems = (): SyncRunItem[] => items().filter((item) => item.kind !== 'error')
  const connectUrl = (): string | null => runErrors().map(authorizeUrl).find((url) => url !== null) ?? null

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

      <For each={runErrors()}>
        {(item) => (
          <p class="sync-run-error">
            {m.worklogsync_run_aborted({
              reason: authorizeUrl(item) !== null ? m.worklogsync_reason_unauthorized() : reasonText(item.reason),
            })}
          </p>
        )}
      </For>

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
                  <td>{item.day ?? '—'}</td>
                  <td>{item.issue_key ?? '—'}</td>
                  <td>{reasonText(item.reason)}</td>
                </tr>
              )}
            </For>
          </tbody>
        </table>
      </Show>

      <Show
        when={connectUrl()}
        fallback={<Show when={nextStep(props.run)}>{(text) => <p class="sync-next-step">{text()}</p>}</Show>}
      >
        {(url) => (
          <p class="sync-next-step">
            {m.worklogsync_next_step_connect()} <a href={url()}>{m.worklogsync_connect_jira()}</a>
          </p>
        )}
      </Show>

      <Show when={otherItems().length > 0}>
        <ul class="sync-items">
          <For each={otherItems()}>
            {(item) => (
              <li class="sync-item">
                <span class={`sync-item-kind is-${item.kind}`}>{item.kind}</span>
                <Show when={item.issue_key}>
                  <span class="sync-item-issue">{item.issue_key}</span>
                </Show>
                <span class="sync-item-reason">{item.reason}</span>
              </li>
            )}
          </For>
        </ul>
      </Show>
    </div>
  )
}
