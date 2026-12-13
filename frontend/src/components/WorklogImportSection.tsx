/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { useQuery, useQueryClient } from '@tanstack/solid-query'
import { createSignal, Match, Show, Switch, type JSX } from 'solid-js'

import { apiErrorMessage } from '../api/client'
import { jiraConnectionsQuery } from '../api/jiraConnections'
import { activitiesQuery, refreshEntriesAndWorktime, ticketSystemsQuery, type NamedOption } from '../api/queries'
import { createSyncRun, worklogSyncKeys, type CreateRunPayload, type SyncRun } from '../api/worklogSync'
import { appConfig, hasRole } from '../config'
import { isoDate } from '../lib/format'
import { LabeledDateField } from './DateField'
import { HelpPopover } from './HelpPopover'
import { SearchableSelect } from './SearchableSelect'
import { SyncRunSummary } from './SyncRunSummary'
import { m } from '../paraglide/messages.js'

// A run that ran to its end: completed, or completed with item errors (#1095).
const finished = (run: SyncRun): boolean => run.status === 'completed' || run.status === 'completed_with_errors'

// The default import window is the current month up to today: the common case is
// "pull in what I logged in Jira this month".
function firstOfMonth(): string {
  const now = new Date()

  return isoDate(new Date(now.getFullYear(), now.getMonth(), 1))
}

/**
 * Settings → self-service Jira worklog import (ADR-023 use case 1). A two-step
 * flow mirroring the Security section's multi-`<Show>` shape: **Preview** runs a
 * dry-run import (`dry_run:true`) and shows its {@link SyncRunSummary}, then
 * **Execute import** runs it for real (`dry_run:false`). The run is scoped to the
 * current user (self-service; the backend enforces that for non-admins anyway),
 * so no user picker is offered here.
 */
export function WorklogImportSection(): JSX.Element {
  const queryClient = useQueryClient()
  // /getTicketSystems is ROLE_ADMIN. A non-admin picks from the Jira systems the
  // open /api/v2/jira/connections lists, the same ones Jira connect offers (#1073).
  const isAdmin = hasRole('ROLE_ADMIN')
  const adminTicketSystems = useQuery(() => ({ ...ticketSystemsQuery(), enabled: isAdmin }))
  const jiraConnections = useQuery(() => ({ ...jiraConnectionsQuery(), enabled: !isAdmin }))
  const ticketSystemOptions = (): NamedOption[] | undefined => isAdmin
    ? adminTicketSystems.data
    : jiraConnections.data?.connections.map((connection) => ({ id: connection.ticket_system_id, label: connection.ticket_system_name }))
  const activities = useQuery(activitiesQuery)

  const [ticketSystemId, setTicketSystemId] = createSignal(0)
  const [from, setFrom] = createSignal(firstOfMonth())
  const [to, setTo] = createSignal(isoDate(new Date()))
  const [activityId, setActivityId] = createSignal(0)
  const [busy, setBusy] = createSignal(false)
  const [error, setError] = createSignal('')
  // The dry-run summary (Preview) and the executed-run summary (Execute) are held
  // separately so Execute replaces the preview with the real result + a status.
  const [preview, setPreview] = createSignal<SyncRun | null>(null)
  const [result, setResult] = createSignal<SyncRun | null>(null)

  const canRun = (): boolean => ticketSystemId() > 0 && !busy()

  function payload(dryRun: boolean): CreateRunPayload {
    return {
      type: 'import',
      ticket_system_id: ticketSystemId(),
      from: from(),
      to: to(),
      users: [appConfig().userName],
      ...(activityId() > 0 ? { default_activity_id: activityId() } : {}),
      dry_run: dryRun,
    }
  }

  async function runImport(dryRun: boolean): Promise<void> {
    if (!canRun()) {
      return
    }
    setBusy(true)
    setError('')
    // Unmount the previous outcome before the request: a role="alert" node that
    // stays in the DOM with the same text is not announced a second time. Execute
    // keeps the preview it was started from (its button holds focus, and a thrown
    // request leaves it there to retry); a failed preview offers no Execute anyway.
    setResult(null)
    if (dryRun) {
      setPreview(null)
    }
    try {
      const run = await createSyncRun(payload(dryRun))
      if (dryRun) {
        setPreview(run)
        setResult(null)
      } else {
        setResult(run)
        setPreview(null)
        // A real import can park entries as conflicts — refresh any open list.
        void queryClient.invalidateQueries({ queryKey: worklogSyncKeys.conflicts })
        // It also created entries — refresh the worklog grid and the header
        // day/week/month totals, which don't observe the entries cache (#620).
        void refreshEntriesAndWorktime(queryClient)
      }
    } catch (caught) {
      setError(apiErrorMessage(caught, dryRun ? m.worklogsync_preview_error() : m.worklogsync_import_error()))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div class="stack-form">
      {/* aria-labelledby names the group from the title span alone: the help
          trigger keeps its visual spot in the legend, but its "Help: …"
          aria-label stays out of the group's accessible name. */}
      <fieldset class="settings-group" aria-labelledby="worklog-import-title">
        <legend>
          <span id="worklog-import-title">{m.worklogsync_import_title()}</span>
          <HelpPopover topic={m.worklogsync_import_title()}>{m.settings_help_import_dryrun()}</HelpPopover>
        </legend>
        <p class="settings-section-hint">{m.worklogsync_import_intro()}</p>

        <div class="security-block">
          <SearchableSelect
            label={m.worklogsync_ticket_system()}
            value={ticketSystemId()}
            onChange={(value) => setTicketSystemId(typeof value === 'number' ? value : (value[0] ?? 0))}
            options={ticketSystemOptions()}
            allLabel="—"
            disabled={busy()}
          />

          <LabeledDateField label={m.worklogsync_from()} value={from()} onChange={setFrom} disabled={busy()} calendar />

          <LabeledDateField label={m.worklogsync_to()} value={to()} onChange={setTo} disabled={busy()} calendar />

          <SearchableSelect
            label={m.worklogsync_default_activity()}
            value={activityId()}
            onChange={(value) => setActivityId(typeof value === 'number' ? value : (value[0] ?? 0))}
            options={activities.data}
            allLabel="—"
            disabled={busy()}
          />

          <div class="form-actions">
            {/* aria-disabled while a run starts: a disabled button drops the keyboard
                focus it holds to <body> (WCAG 2.4.3). runImport() ignores a second click. */}
            <button type="button" class="primary-button" disabled={ticketSystemId() <= 0} aria-disabled={busy() ? 'true' : undefined} onClick={() => void runImport(true)}>
              {busy() ? m.app_saving() : m.worklogsync_preview()}
            </button>
          </div>

          {/* Preview result: a dry-run summary with an explicit "nothing yet" note
              and the button that commits the import. A preview that finished with
              item errors (completed_with_errors) warns with their count but still offers the
              import, so one unreadable issue does not block the rest (#1095). A
              preview run that did not finish (201 with a failed run, e.g. no Jira
              token) is an error and offers nothing to execute (#1049). */}
          <Show when={preview()}>
            {(run) => (
              <div class="sync-preview">
                <Switch fallback={<p role="alert" class="form-status is-error">{m.worklogsync_preview_error()}</p>}>
                  <Match when={run().status === 'completed'}>
                    <p role="status" class="form-status is-ok">{m.worklogsync_dryrun_note()}</p>
                  </Match>
                  <Match when={run().status === 'completed_with_errors'}>
                    <p role="alert" class="form-status is-warning">
                      {m.worklogsync_preview_with_errors({ count: run().counters.errors ?? 0 })}
                    </p>
                  </Match>
                </Switch>
                <SyncRunSummary run={run()} showStatus={false} />
                <Show when={finished(run())}>
                  <div class="form-actions">
                    <button type="button" class="primary-button" disabled={ticketSystemId() <= 0} aria-disabled={busy() ? 'true' : undefined} onClick={() => void runImport(false)}>
                      {busy() ? m.app_saving() : m.worklogsync_execute()}
                    </button>
                  </div>
                </Show>
              </div>
            )}
          </Show>

          {/* Final result after a real import. */}
          <Show when={result()}>
            {(run) => (
              <div class="sync-result">
                {/* The run is created with 201 even when it ended failed: only a
                    completed run is "Import complete" (#1049); a run that completed
                    with item errors is a warning naming their count (#1095);
                    anything else is an error. */}
                <Switch fallback={<p role="alert" class="form-status is-error">{m.worklogsync_import_error()}</p>}>
                  <Match when={run().status === 'completed'}>
                    <p role="status" class="form-status is-ok">{m.worklogsync_import_done()}</p>
                  </Match>
                  <Match when={run().status === 'completed_with_errors'}>
                    <p role="alert" class="form-status is-warning">
                      {m.worklogsync_import_with_errors({ count: run().counters.errors ?? 0 })}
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
      </fieldset>
    </div>
  )
}
