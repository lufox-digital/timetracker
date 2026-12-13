/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { cleanup, fireEvent, screen, waitFor } from '@solidjs/testing-library'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { expectBusyButtonKeepsFocus, never } from '../test/busyButton'
import { axe } from 'vitest-axe'

import { renderWithProviders } from '../test/renderWithProviders'
import { dateFormatPlaceholder } from '../lib/dateFormat'
import type { SyncRun } from '../api/worklogSync'

const createSyncRun = vi.fn()
const getJson = vi.fn()
const updateWorktime = vi.fn()

// A real import creates entries, so the component refreshes the header
// worktime totals (#620) — spy on that imperative bridge.
vi.mock('../header', () => ({
  updateWorktime: (...args: unknown[]) => updateWorktime(...args),
}))

vi.mock('../api/worklogSync', () => ({
  createSyncRun: (...args: unknown[]) => createSyncRun(...args),
  worklogSyncKeys: {
    runs: ['worklog-sync', 'runs'],
    conflicts: ['worklog-sync', 'conflicts'],
  },
}))

vi.mock('../api/client', () => ({
  apiErrorMessage: (error: unknown, fallback: string) =>
    error instanceof Error && error.message ? error.message : fallback,
  getJson: (...args: unknown[]) => getJson(...args),
}))

const { WorklogImportSection } = await import('./WorklogImportSection')

// Pick an option in a SearchableSelect (single) combobox: open its trigger by the
// field label, then choose the seeded option once the popup mounts it.
async function pickOption(comboboxLabel: string, optionName: string): Promise<void> {
  fireEvent.click(screen.getByRole('button', { name: comboboxLabel }))
  fireEvent.click(await screen.findByRole('option', { name: optionName }))
}

function makeRun(overrides: Partial<SyncRun> = {}): SyncRun {
  return {
    id: 1,
    type: 'import',
    status: 'completed',
    ticket_system_id: 1,
    triggered_by: 'unittest',
    scope: {},
    counters: {},
    started_at: '2026-07-10T08:00:00+00:00',
    finished_at: '2026-07-10T08:01:00+00:00',
    ...overrides,
  }
}

function mockRefs(): void {
  getJson.mockImplementation((path: string) => {
    if (path === '/getTicketSystems') {
      return Promise.resolve([{ ticketSystem: { id: 1, name: 'Jira Cloud', active: true } }])
    }
    if (path === '/getActivities') {
      return Promise.resolve([{ activity: { id: 2, name: 'Development' } }])
    }

    return Promise.resolve([])
  })
}

// The run a failing sync answers with (#1049).
function failedRun(): SyncRun {
  return makeRun({ status: 'failed', counters: { errors: 1 } })
}

// A run request that stays pending until the test settles it, so the state
// between a retry click and its answer can be observed.
function pendingRun(): { request: () => Promise<SyncRun>; settle: (run: SyncRun) => void } {
  let settle: (run: SyncRun) => void = () => {}
  return { request: () => new Promise<SyncRun>((resolve) => (settle = resolve)), settle: (run) => settle(run) }
}

function previewAlert(container: HTMLElement): Element | null {
  return container.querySelector('.sync-preview [role="alert"]')
}

function resultAlert(container: HTMLElement): Element | null {
  return container.querySelector('.sync-result [role="alert"]')
}

afterEach(() => {
  cleanup()
  createSyncRun.mockReset()
  getJson.mockReset()
  updateWorktime.mockReset()
})

describe('WorklogImportSection', () => {
  it('previews (dry run) then executes the import, scoped to the current user', async () => {
    mockRefs()
    // Dry runs report would_create; a real import reports created.
    createSyncRun.mockImplementation((payload: { dry_run?: boolean }) =>
      Promise.resolve(
        makeRun({ counters: payload.dry_run ? { would_create: 2 } : { created: 2 } }),
      ),
    )
    const { container, queryClient } = renderWithProviders(() => <WorklogImportSection />)
    const invalidate = vi.spyOn(queryClient, 'invalidateQueries')

    // Exact group name: the "Help: …" trigger inside the legend is kept out of
    // the accessible name by the fieldset's aria-labelledby.
    expect(screen.getByRole('group', { name: 'Import Jira worklogs' })).toBeInTheDocument()

    // Pick the ticket system and default activity in their searchable comboboxes.
    await pickOption('Ticket system', 'Jira Cloud')
    await pickOption('Default activity', 'Development')

    // Step 1: preview → dry_run:true, scoped to the current user (unittest).
    fireEvent.click(screen.getByRole('button', { name: 'Preview' }))
    await waitFor(() => expect(createSyncRun).toHaveBeenCalledTimes(1))
    expect(createSyncRun).toHaveBeenLastCalledWith(
      expect.objectContaining({
        type: 'import',
        ticket_system_id: 1,
        default_activity_id: 2,
        users: ['unittest'],
        dry_run: true,
      }),
    )
    // The dry-run summary + "nothing imported yet" note appear.
    await waitFor(() => expect(screen.getByText('Would create')).toBeInTheDocument())
    expect(screen.getByText('Preview only — nothing has been imported yet.')).toBeInTheDocument()
    // A dry run writes nothing — the worklog/header must not refresh yet (#620).
    expect(updateWorktime).not.toHaveBeenCalled()

    // Step 2: execute → dry_run:false, success status, conflicts invalidated.
    fireEvent.click(screen.getByRole('button', { name: 'Execute import' }))
    await waitFor(() => expect(createSyncRun).toHaveBeenCalledTimes(2))
    expect(createSyncRun).toHaveBeenLastCalledWith(
      expect.objectContaining({ type: 'import', ticket_system_id: 1, dry_run: false }),
    )
    // Each SearchableSelect carries its own aria-live status region, so scope the
    // success assertion to the import form's success status paragraph.
    await waitFor(() => expect(container.querySelector('.form-status.is-ok')).toHaveTextContent('Import complete.'))
    expect(screen.getByText('Created')).toBeInTheDocument()
    expect(invalidate).toHaveBeenCalledWith({ queryKey: ['worklog-sync', 'conflicts'] })
    // The real import created entries: the worklog grid and the header
    // day/week/month totals refresh too (#620).
    expect(invalidate).toHaveBeenCalledWith({ queryKey: ['tracking-entries'] })
    expect(updateWorktime).toHaveBeenCalledTimes(1)

    expect(await axe(container)).toHaveNoViolations()
  })

  it('surfaces a failure as an alert and does not announce success', async () => {
    mockRefs()
    createSyncRun.mockRejectedValue(new Error('Jira unreachable'))
    const { container } = renderWithProviders(() => <WorklogImportSection />)

    await pickOption('Ticket system', 'Jira Cloud')
    fireEvent.click(screen.getByRole('button', { name: 'Preview' }))

    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Jira unreachable'))
    // No success status paragraph on failure (SearchableSelects keep their own
    // aria-live status regions, so target the success class rather than role).
    expect(container.querySelector('.form-status.is-ok')).not.toBeInTheDocument()

    expect(await axe(container)).toHaveNoViolations()
  })

  it.each(['From', 'To'])('names the %s date field by its label alone, with the date format as its description', (label) => {
    mockRefs()
    renderWithProviders(() => <WorklogImportSection />)

    // The format hint is the description, not part of the name (#1091).
    expect(screen.getByRole('textbox', { name: label })).toHaveAccessibleDescription(dateFormatPlaceholder())
    // jsdom leaves a button inside the <label> out of the name; Chromium adds its
    // aria-label ("From Open calendar"), so the calendar trigger must sit outside.
    expect((screen.getByRole('textbox', { name: label }) as HTMLInputElement).labels?.[0]?.querySelector('button')).toBeNull()
  })

  it('reports an import run that ended failed as an alert, not as complete (#1049)', async () => {
    mockRefs()
    // The preview completes; the real import comes back as a failed run.
    createSyncRun
      .mockResolvedValueOnce(makeRun({ counters: { would_create: 1 } }))
      .mockResolvedValueOnce(
        makeRun({
          status: 'failed',
          counters: {},
          items: [
            {
              kind: 'error',
              issue_key: null,
              remote_worklog_id: null,
              entry_id: null,
              day: null,
              author: null,
              reason: 'Jira: some database went away',
              payload: null,
              created_at: '2026-07-10T08:00:30+00:00',
            },
          ],
        }),
      )
    const { container } = renderWithProviders(() => <WorklogImportSection />)

    await pickOption('Ticket system', 'Jira Cloud')
    await pickOption('Default activity', 'Development')
    fireEvent.click(screen.getByRole('button', { name: 'Preview' }))
    await waitFor(() => expect(screen.getByRole('button', { name: 'Execute import' })).toBeInTheDocument())
    fireEvent.click(screen.getByRole('button', { name: 'Execute import' }))

    await waitFor(() => expect(container.querySelector('.sync-result .form-status')).toBeInTheDocument())
    const status = container.querySelector('.sync-result .form-status')
    expect(status).toHaveTextContent('Import failed.')
    expect(status).toHaveClass('is-error')
    expect(status).toHaveAttribute('role', 'alert')
    expect(screen.queryByText('Import complete.')).not.toBeInTheDocument()
    // Said once, with the cause as a sentence, not as a row of failed items (#1095).
    expect(container.querySelector('.sync-result .sync-status')).not.toBeInTheDocument()
    expect(container.querySelector('.sync-run-error')).toHaveTextContent('The run stopped: Jira: some database went away')
    expect(container.querySelector('.sync-failed')).not.toBeInTheDocument()
  })

  it('reports an import run that completed with item errors as a warning naming the error count (#1095)', async () => {
    mockRefs()
    createSyncRun
      .mockResolvedValueOnce(makeRun({ counters: { would_create: 2 } }))
      .mockResolvedValueOnce(makeRun({ status: 'completed_with_errors', counters: { created: 1, errors: 2 } }))
    const { container } = renderWithProviders(() => <WorklogImportSection />)

    await pickOption('Ticket system', 'Jira Cloud')
    await pickOption('Default activity', 'Development')
    fireEvent.click(screen.getByRole('button', { name: 'Preview' }))
    fireEvent.click(await screen.findByRole('button', { name: 'Execute import' }))

    await waitFor(() => expect(container.querySelector('.sync-result .form-status')).toBeInTheDocument())
    const status = container.querySelector('.sync-result .form-status')
    expect(status).toHaveTextContent('Import completed with errors — failed: 2.')
    expect(status).toHaveClass('is-warning')
    expect(status).toHaveAttribute('role', 'alert')
    expect(screen.queryByText('Import complete.')).not.toBeInTheDocument()
    expect(container.querySelector('.form-status.is-ok')).not.toBeInTheDocument()

    expect(await axe(container)).toHaveNoViolations()
  })

  it('warns about the errors of a preview that completed with item errors and still offers the execute (#1095)', async () => {
    mockRefs()
    // One unreadable issue must not block importing the rest of the window.
    createSyncRun.mockResolvedValue(
      makeRun({ status: 'completed_with_errors', scope: { dry_run: true }, counters: { would_create: 4, errors: 1 } }),
    )
    const { container } = renderWithProviders(() => <WorklogImportSection />)

    await pickOption('Ticket system', 'Jira Cloud')
    fireEvent.click(screen.getByRole('button', { name: 'Preview' }))

    await waitFor(() => expect(container.querySelector('.sync-preview .form-status')).toBeInTheDocument())
    const status = container.querySelector('.sync-preview .form-status')
    expect(status).toHaveTextContent('Preview only — nothing has been imported yet. Failed: 1.')
    expect(status).toHaveClass('is-warning')
    expect(status).toHaveAttribute('role', 'alert')
    expect(container.querySelector('.form-status.is-ok')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Execute import' })).toBeEnabled()

    expect(await axe(container)).toHaveNoViolations()
  })

  it('reports a preview run that ended failed as an alert and offers no execute (#1049)', async () => {
    mockRefs()
    // The backend answers 201 with a failed run, e.g. when the Jira OAuth token is missing.
    createSyncRun.mockResolvedValue(failedRun())
    const { container } = renderWithProviders(() => <WorklogImportSection />)

    await pickOption('Ticket system', 'Jira Cloud')
    fireEvent.click(screen.getByRole('button', { name: 'Preview' }))

    await waitFor(() => expect(container.querySelector('.sync-preview .form-status')).toBeInTheDocument())
    const status = container.querySelector('.sync-preview .form-status')
    // A preview imports nothing, so its failure must not read as a failed import.
    expect(status).toHaveTextContent('Preview failed — nothing was imported.')
    expect(status).not.toHaveTextContent('Import failed.')
    expect(status).toHaveClass('is-error')
    expect(status).toHaveAttribute('role', 'alert')
    expect(screen.queryByText('Preview only — nothing has been imported yet.')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Execute import' })).not.toBeInTheDocument()
    expect(createSyncRun).toHaveBeenCalledTimes(1)

    expect(await axe(container)).toHaveNoViolations()
  })

  it('falls back to the preview error, not the import error, when a preview request fails without a message', async () => {
    mockRefs()
    createSyncRun.mockRejectedValue(new Error(''))
    renderWithProviders(() => <WorklogImportSection />)

    await pickOption('Ticket system', 'Jira Cloud')
    fireEvent.click(screen.getByRole('button', { name: 'Preview' }))

    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Preview failed — nothing was imported.'))
  })

  it('re-mounts the failed-preview alert on a retry so a second identical failure is announced again', async () => {
    mockRefs()
    const retry = pendingRun()
    createSyncRun.mockResolvedValueOnce(failedRun()).mockImplementationOnce(retry.request)
    const { container } = renderWithProviders(() => <WorklogImportSection />)

    await pickOption('Ticket system', 'Jira Cloud')
    fireEvent.click(screen.getByRole('button', { name: 'Preview' }))
    await waitFor(() => expect(previewAlert(container)).toBeInTheDocument())
    const firstAlert = previewAlert(container)

    // While the retry is pending, the old alert is gone: a live region that only
    // stays in the DOM with the same text is not announced a second time.
    fireEvent.click(screen.getByRole('button', { name: 'Preview' }))
    await waitFor(() => expect(createSyncRun).toHaveBeenCalledTimes(2))
    expect(previewAlert(container)).not.toBeInTheDocument()

    retry.settle(failedRun())
    await waitFor(() => expect(previewAlert(container)).toBeInTheDocument())
    expect(previewAlert(container)).not.toBe(firstAlert)
  })

  it('removes a failed import result while the next preview is pending', async () => {
    mockRefs()
    const retry = pendingRun()
    createSyncRun
      .mockResolvedValueOnce(makeRun({ counters: { would_create: 1 } }))
      .mockResolvedValueOnce(failedRun())
      .mockImplementationOnce(retry.request)
    const { container } = renderWithProviders(() => <WorklogImportSection />)

    await pickOption('Ticket system', 'Jira Cloud')
    fireEvent.click(screen.getByRole('button', { name: 'Preview' }))
    fireEvent.click(await screen.findByRole('button', { name: 'Execute import' }))
    await waitFor(() => expect(resultAlert(container)).toBeInTheDocument())

    fireEvent.click(screen.getByRole('button', { name: 'Preview' }))
    await waitFor(() => expect(createSyncRun).toHaveBeenCalledTimes(3))
    expect(resultAlert(container)).not.toBeInTheDocument()

    retry.settle(makeRun({ counters: { would_create: 1 } }))
    await waitFor(() => expect(screen.getByRole('button', { name: 'Execute import' })).toBeInTheDocument())
  })

  it('keeps the preview and its execute button when the execute request throws', async () => {
    mockRefs()
    createSyncRun
      .mockResolvedValueOnce(makeRun({ counters: { would_create: 1 } }))
      .mockRejectedValueOnce(new Error('Jira unreachable'))
    renderWithProviders(() => <WorklogImportSection />)

    await pickOption('Ticket system', 'Jira Cloud')
    fireEvent.click(screen.getByRole('button', { name: 'Preview' }))
    fireEvent.click(await screen.findByRole('button', { name: 'Execute import' }))

    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Jira unreachable'))
    // The user can retry the import from the same preview without previewing again.
    expect(screen.getByRole('button', { name: 'Execute import' })).toBeEnabled()
    expect(screen.getByText('Preview only — nothing has been imported yet.')).toBeInTheDocument()
  })

  it('disables the preview until a ticket system is chosen', async () => {
    mockRefs()
    renderWithProviders(() => <WorklogImportSection />)

    // Preview stays disabled until a ticket system is chosen.
    expect(screen.getByRole('button', { name: 'Preview' })).toBeDisabled()

    await pickOption('Ticket system', 'Jira Cloud')
    await waitFor(() => expect(screen.getByRole('button', { name: 'Preview' })).toBeEnabled())
  })
})

// #1073: /getTicketSystems is ROLE_ADMIN. A non-admin picks from the Jira
// systems listed by the open /api/v2/jira/connections instead.
describe('WorklogImportSection for a non-admin (#1073)', () => {
  const adminRoles = window.APP_CONFIG!.roles

  afterEach(() => {
    window.APP_CONFIG!.roles = adminRoles
  })

  it('offers the Jira systems from /api/v2/jira/connections and never requests /getTicketSystems', async () => {
    window.APP_CONFIG!.roles = ['ROLE_USER']
    getJson.mockImplementation((path: string) => {
      if (path === '/getTicketSystems') return Promise.reject(new Error('403 Forbidden'))
      if (path === '/api/v2/jira/connections') {
        return Promise.resolve({ connections: [{ ticket_system_id: 1, ticket_system_name: 'Jira Cloud', connected: true, connect_url: '/jira/connect/1' }] })
      }
      if (path === '/getActivities') return Promise.resolve([{ activity: { id: 2, name: 'Development' } }])

      return Promise.resolve([])
    })
    createSyncRun.mockResolvedValue(makeRun({ counters: { would_create: 1 } }))
    renderWithProviders(() => <WorklogImportSection />)

    await pickOption('Ticket system', 'Jira Cloud')
    await pickOption('Default activity', 'Development')
    fireEvent.click(screen.getByRole('button', { name: 'Preview' }))

    await waitFor(() => expect(createSyncRun).toHaveBeenCalledWith(expect.objectContaining({ ticket_system_id: 1, dry_run: true })))
    expect(getJson.mock.calls.map((call) => call[0])).not.toContain('/getTicketSystems')
  })
})

describe('WorklogImportSection while a run starts', () => {
  it('keeps the preview button focusable and ignores a second click', async () => {
    mockRefs()
    createSyncRun.mockReturnValue(never())
    renderWithProviders(() => <WorklogImportSection />)
    await pickOption('Ticket system', 'Jira Cloud')
    const preview = screen.getByRole('button', { name: 'Preview' })
    await waitFor(() => expect(preview).toBeEnabled())
    fireEvent.click(preview)

    await waitFor(() => expectBusyButtonKeepsFocus(preview))
    fireEvent.click(preview)
    expect(createSyncRun).toHaveBeenCalledTimes(1)
  })
})
