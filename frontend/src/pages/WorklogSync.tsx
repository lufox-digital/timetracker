/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { useQuery, useQueryClient } from '@tanstack/solid-query'
import { createSignal, For, Match, Show, Switch, type JSX } from 'solid-js'

import { apiErrorMessage } from '../api/client'
import { refreshEntriesAndWorktime, ticketSystemsQuery, usersQuery } from '../api/queries'
import {
  createSyncRun,
  syncRunQuery,
  syncRunsQuery,
  worklogSyncKeys,
  type CreateRunPayload,
  type SyncRun,
} from '../api/worklogSync'
import { ConflictList } from '../components/ConflictList'
import { LabeledDateField } from '../components/DateField'
import { SearchableSelect } from '../components/SearchableSelect'
import { counterLabel, SyncRunSummary } from '../components/SyncRunSummary'
import { hasRole } from '../config'
import { isoDate } from '../lib/format'
import { m } from '../paraglide/messages.js'

const RUN_TYPES = ['verify', 'import', 'sync'] as const
type RunType = (typeof RUN_TYPES)[number]

/** Normalize a SearchableSelect value (single id or id array) to an id list,
 *  dropping the 0 = "none" sentinel. */
function toIdArray(value: number | number[]): number[] {
  if (Array.isArray(value)) {
    return value
  }

  return value > 0 ? [value] : []
}

const typeLabels: Record<RunType, () => string> = {
  verify: m.worklogsync_type_verify,
  import: m.worklogsync_type_import,
  sync: m.worklogsync_type_sync,
}
// The history also lists the Personio runs, which are started elsewhere.
const historyTypeLabels: Record<string, () => string> = {
  ...typeLabels,
  personio_export: m.worklogsync_type_personio_export,
  personio_import: m.worklogsync_type_personio_import,
}
const typeLabel = (type: string): string => (historyTypeLabels[type] ?? (() => type))()

// Status value → localized badge label; an unknown status falls back to its raw
// value (paired with the is-<status> class) so a future backend status still reads.
const statusLabels: Record<string, () => string> = {
  running: m.worklogsync_status_running,
  partial: m.worklogsync_status_partial,
  completed: m.worklogsync_status_completed,
  completed_with_errors: m.worklogsync_status_completed_with_errors,
  failed: m.worklogsync_status_failed,
}
const statusLabel = (status: string): string => (statusLabels[status] ?? (() => status))()

// The default trigger window is the current month up to today — the common case.
function firstOfMonth(): string {
  const now = new Date()

  return isoDate(new Date(now.getFullYear(), now.getMonth(), 1))
}

function formatDate(iso: string | null): string {
  if (!iso) {
    return '—'
  }
  const date = new Date(iso)

  return Number.isNaN(date.getTime()) ? iso : date.toLocaleString()
}

// A compact one-line counters summary for the history row (the full breakdown is
// in the run detail's SyncRunSummary), with the detail's labels (#1095).
function countersSummary(counters: Record<string, number>): string {
  const entries = Object.entries(counters)
  if (entries.length === 0) {
    return '—'
  }

  return entries.map(([key, value]) => `${counterLabel(key)} ${value}`).join(' · ')
}

/**
 * The admin worklog-sync area (ADR-023 §6): trigger a run, browse the run
 * history (with per-run detail), and resolve conflicts. Rendered as a non-CRUD
 * Administration sub-page (see Admin.tsx), so it already sits behind the
 * ROLE_ADMIN route guard; the in-component gate keeps a direct render honest.
 */
export default function WorklogSync(): JSX.Element {
  return (
    <Show when={hasRole('ROLE_ADMIN')}>
      <WorklogSyncArea />
    </Show>
  )
}

function WorklogSyncArea(): JSX.Element {
  const queryClient = useQueryClient()
  const ticketSystems = useQuery(ticketSystemsQuery)

  // Trigger form.
  const [type, setType] = createSignal<RunType>('verify')
  const [ticketSystemId, setTicketSystemId] = createSignal(0)
  const [from, setFrom] = createSignal(firstOfMonth())
  const [to, setTo] = createSignal(isoDate(new Date()))
  // Selected TT users, held as ids; mapped back to usernames for the payload
  // (the API targets users by name — see buildPayload).
  const [selectedUserIds, setSelectedUserIds] = createSignal<number[]>([])
  const [dryRun, setDryRun] = createSignal(true)
  const [busy, setBusy] = createSignal(false)
  const [error, setError] = createSignal('')
  const [result, setResult] = createSignal<SyncRun | null>(null)

  // Run history: an optional ticket-system filter + the run opened for detail.
  const [historyFilter, setHistoryFilter] = createSignal(0)
  const [selectedRunId, setSelectedRunId] = createSignal<number | null>(null)

  // TT users for the target dropdown (empty selection = all users).
  const userOptions = useQuery(() => usersQuery())

  const runs = useQuery(() => syncRunsQuery(historyFilter() > 0 ? historyFilter() : undefined))
  const runDetail = useQuery(() => ({
    ...syncRunQuery(selectedRunId() ?? 0),
    enabled: selectedRunId() !== null,
  }))

  const canRun = (): boolean => ticketSystemId() > 0 && !busy()

  function buildPayload(): CreateRunPayload {
    // A sync run targets at most one user; verify/import accept several.
    const ids = type() === 'sync' ? selectedUserIds().slice(0, 1) : selectedUserIds()
    // The API identifies target users by username, so map the picked ids back to
    // their names (the same payload the native <select> of usernames produced).
    const users = ids
      .map((id) => userOptions.data?.find((option) => option.id === id)?.label)
      .filter((name): name is string => name !== undefined)

    return {
      type: type(),
      ticket_system_id: ticketSystemId(),
      from: from(),
      to: to(),
      ...(users.length > 0 ? { users } : {}),
      dry_run: dryRun(),
    }
  }

  async function trigger(): Promise<void> {
    if (!canRun()) {
      return
    }
    setBusy(true)
    setError('')
    // Unmount the previous run's outcome first: a role="alert" node that stays in
    // the DOM with the same text is not announced again on a repeated failure.
    setResult(null)
    try {
      const run = await createSyncRun(buildPayload())
      setResult(run)
      // A new run belongs at the top of the history — refresh it.
      void queryClient.invalidateQueries({ queryKey: worklogSyncKeys.runs })
      if (!dryRun()) {
        // A real run can create or change entries — refresh the worklog grid and
        // the header day/week/month totals, which don't observe the entries
        // cache (#620). A dry run writes nothing, so it skips the refresh.
        void refreshEntriesAndWorktime(queryClient)
      }
    } catch (caught) {
      setError(apiErrorMessage(caught, m.worklogsync_run_error()))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div class="worklog-sync">
      {/* Region 1 — trigger a run. */}
      <section class="status-group">
        <h2 class="status-group-title">{m.worklogsync_trigger()}</h2>
        <div class="stack-form">
          <div class="security-block">
            <label class="field">
              <span>{m.worklogsync_type()}</span>
              <select
                value={type()}
                disabled={busy()}
                onChange={(event) => setType(event.currentTarget.value as RunType)}
              >
                <For each={RUN_TYPES}>{(runType) => <option value={runType}>{typeLabels[runType]()}</option>}</For>
              </select>
            </label>

            <SearchableSelect
              label={m.worklogsync_ticket_system()}
              value={ticketSystemId()}
              onChange={(value) => setTicketSystemId(typeof value === 'number' ? value : (value[0] ?? 0))}
              options={ticketSystems.data}
              allLabel="—"
              disabled={busy()}
            />

            <LabeledDateField label={m.worklogsync_from()} value={from()} onChange={setFrom} disabled={busy()} calendar />

            <LabeledDateField label={m.worklogsync_to()} value={to()} onChange={setTo} disabled={busy()} calendar />

            {/* A sync run targets a single user (the backend rejects >1 with 422);
                verify/import accept several. Remount across the mode switch so
                Ark's combobox re-inits single vs multiple cleanly. Each
                SearchableSelect is its own .field (label + control); the hint is a
                sibling — a wrapping .field would nest a grid inside the
                .stack-form label/control grid and squeeze the control. */}
            <Show
              when={type() === 'sync'}
              fallback={
                <SearchableSelect
                  label={m.worklogsync_users()}
                  multiple
                  value={selectedUserIds()}
                  onChange={(value) => setSelectedUserIds(toIdArray(value))}
                  options={userOptions.data}
                  disabled={busy()}
                />
              }
            >
              <SearchableSelect
                label={m.worklogsync_users()}
                value={selectedUserIds()[0] ?? 0}
                onChange={(value) => setSelectedUserIds(toIdArray(value))}
                options={userOptions.data}
                allLabel="—"
                disabled={busy()}
              />
            </Show>
            <small class="field-hint">{m.worklogsync_users_hint()}</small>

            <label class="field-check">
              <input
                type="checkbox"
                checked={dryRun()}
                disabled={busy()}
                onInput={(event) => setDryRun(event.currentTarget.checked)}
              />
              <span>{m.worklogsync_dryrun()}</span>
            </label>

            <div class="form-actions">
              {/* aria-disabled while a run starts: a disabled button drops the keyboard
                  focus it holds to <body> (WCAG 2.4.3). trigger() ignores a second click. */}
              <button type="button" class="primary-button" disabled={ticketSystemId() <= 0} aria-disabled={busy() ? 'true' : undefined} onClick={() => void trigger()}>
                {busy() ? m.app_saving() : m.worklogsync_trigger()}
              </button>
            </div>

            <Show when={result()}>
              {(run) => (
                <div class="sync-result">
                  {/* The run is created with 201 even when it ended failed: only a
                      completed run is a success status (#1049); a run that completed
                      with item errors is a warning naming their count (#1095);
                      anything else is an error. */}
                  <Switch fallback={<p role="alert" class="form-status is-error">{statusLabel(run().status)}</p>}>
                    <Match when={run().status === 'completed'}>
                      <p role="status" class="form-status is-ok">{statusLabel(run().status)}</p>
                    </Match>
                    <Match when={run().status === 'completed_with_errors'}>
                      <p role="alert" class="form-status is-warning">
                        {m.worklogsync_run_with_errors({ count: run().counters.errors ?? 0 })}
                      </p>
                    </Match>
                  </Switch>
                  <SyncRunSummary run={run()} showStatus={false} />
                </div>
              )}
            </Show>

            <Show when={error()}>
              <span role="alert" class="form-status is-error">{error()}</span>
            </Show>
          </div>
        </div>
      </section>

      {/* Region 2 — run history, with per-run detail. */}
      <section class="status-group">
        <h2 class="status-group-title">{m.worklogsync_run_history()}</h2>
        <div class="stack-form">
          <SearchableSelect
            label={m.worklogsync_ticket_system()}
            value={historyFilter()}
            onChange={(value) => setHistoryFilter(typeof value === 'number' ? value : (value[0] ?? 0))}
            options={ticketSystems.data}
            allLabel="—"
          />
        </div>

        <Show
          when={(runs.data?.runs.length ?? 0) > 0}
          fallback={<p class="sync-counters-empty">{m.worklogsync_no_runs()}</p>}
        >
          <table class="data-table">
            <thead>
              <tr>
                <th scope="col">{m.worklogsync_type()}</th>
                <th scope="col">{m.worklogsync_run_status()}</th>
                <th scope="col">{m.worklogsync_triggered_by()}</th>
                <th scope="col">{m.worklogsync_run_started()}</th>
                <th scope="col">{m.worklogsync_run_counters()}</th>
              </tr>
            </thead>
            <tbody>
              <For each={runs.data?.runs ?? []}>
                {(run) => (
                  <tr aria-current={selectedRunId() === run.id ? 'true' : undefined}>
                    <td>
                      <button
                        type="button"
                        class="link-button"
                        aria-label={`${m.worklogsync_view_run()}: ${typeLabel(run.type)} ${formatDate(run.started_at)}`}
                        onClick={() => setSelectedRunId(run.id)}
                      >
                        {typeLabel(run.type)}
                      </button>
                    </td>
                    <td>
                      {/* A run that completed with item errors names their count in the
                          list, so it never reads like a plain success (#1095). */}
                      <span class={`sync-status is-${run.status}`}>
                        {run.status === 'completed_with_errors'
                          ? m.worklogsync_run_with_errors({ count: run.counters.errors ?? 0 })
                          : statusLabel(run.status)}
                      </span>
                    </td>
                    <td>{run.triggered_by ?? '—'}</td>
                    <td>{formatDate(run.started_at)}</td>
                    <td>{countersSummary(run.counters)}</td>
                  </tr>
                )}
              </For>
            </tbody>
          </table>
        </Show>

        <Show when={selectedRunId() !== null && runDetail.data}>
          {(run) => (
            <div class="sync-run-detail">
              <h3 class="sync-run-detail-title">
                {m.worklogsync_run_detail_title({ type: typeLabel(run().type), started: formatDate(run().started_at) })}
              </h3>
              <SyncRunSummary run={run()} />
            </div>
          )}
        </Show>
      </section>

      {/* Region 3 — conflict resolution (ADR-023 §2). Admins see every user's
          parked conflicts here (ConflictList defaults to all when no user filter). */}
      <section class="status-group">
        <h2 class="status-group-title">{m.worklogsync_conflicts_title()}</h2>
        <ConflictList />
      </section>
    </div>
  )
}
