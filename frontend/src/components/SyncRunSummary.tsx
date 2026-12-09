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

/**
 * Shared read-only presentation of one sync run: a status badge, a counters
 * table of what was done, the failed items (date, ticket, the reason the remote
 * system gave) with the next step, and the remaining provenance items. Reused by
 * the self-service import and the admin sync area (trigger result and detail).
 */
export function SyncRunSummary(props: { run: SyncRun }) {
  const counters = (): [string, number][] => Object.entries(props.run.counters)
  const failedItems = (): SyncRunItem[] => (props.run.items ?? []).filter((item) => item.kind === 'error')
  const otherItems = (): SyncRunItem[] => (props.run.items ?? []).filter((item) => item.kind !== 'error')

  return (
    <div class="sync-run-summary">
      <p class="sync-status-row">
        <span class="visually-hidden">{m.worklogsync_run_status()}</span>{' '}
        <span class={`sync-status is-${props.run.status}`}>{labelFor(statusLabels, props.run.status)}</span>
      </p>

      <Show
        when={counters().length > 0}
        fallback={<p class="sync-counters-empty" aria-hidden="true">—</p>}
      >
        <table class="sync-counters">
          <tbody>
            <For each={counters()}>
              {([key, value]) => (
                <tr>
                  <th scope="row">{labelFor(counterLabels, key)}</th>
                  <td class="numeric">{value}</td>
                </tr>
              )}
            </For>
          </tbody>
        </table>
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
                  <td>{item.day ?? '—'}</td>
                  <td>{item.issue_key ?? '—'}</td>
                  <td>{item.reason}</td>
                </tr>
              )}
            </For>
          </tbody>
        </table>
      </Show>

      <Show when={nextStep(props.run)}>{(text) => <p class="sync-next-step">{text()}</p>}</Show>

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
