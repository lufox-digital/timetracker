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

// A real (non-dry) run can change entries, so the page refreshes the header
// worktime totals (#620) — spy on that imperative bridge.
vi.mock('../header', () => ({
  updateWorktime: (...args: unknown[]) => updateWorktime(...args),
}))

// syncRunsQuery / syncRunQuery are replaced with factories that resolve seeded
// data; createSyncRun is a spy the trigger form calls.
const RUNS: SyncRun[] = [
  {
    id: 10,
    type: 'import',
    status: 'completed',
    ticket_system_id: 1,
    triggered_by: 'admin',
    scope: {},
    counters: { created: 3 },
    started_at: '2026-07-10T08:00:00+00:00',
    finished_at: '2026-07-10T08:05:00+00:00',
  },
  {
    id: 11,
    type: 'verify',
    status: 'failed',
    ticket_system_id: 1,
    triggered_by: 'admin',
    scope: {},
    counters: { errors: 1 },
    started_at: '2026-07-09T08:00:00+00:00',
    finished_at: null,
  },
  {
    id: 12,
    type: 'sync',
    status: 'completed_with_errors',
    ticket_system_id: 1,
    triggered_by: 'admin',
    scope: {},
    counters: { pushed: 5, errors: 2 },
    started_at: '2026-07-08T08:00:00+00:00',
    finished_at: '2026-07-08T08:02:00+00:00',
  },
  {
    id: 13,
    type: 'personio_export',
    status: 'partial',
    ticket_system_id: null,
    triggered_by: 'admin',
    scope: {},
    counters: { created: 1 },
    started_at: '2026-07-07T08:00:00+00:00',
    finished_at: '2026-07-07T08:01:00+00:00',
  },
  {
    id: 14,
    type: 'personio_import',
    status: 'partial',
    ticket_system_id: null,
    triggered_by: 'admin',
    scope: {},
    counters: { created: 1 },
    started_at: '2026-07-06T08:00:00+00:00',
    finished_at: '2026-07-06T08:01:00+00:00',
  },
]

vi.mock('../api/worklogSync', () => ({
  createSyncRun: (...args: unknown[]) => createSyncRun(...args),
  syncRunsQuery: (ticketSystemId?: number) => ({
    queryKey: ['worklog-sync', 'runs', { ticketSystemId }],
    queryFn: () => Promise.resolve({ runs: RUNS, count: RUNS.length }),
  }),
  syncRunQuery: (id: number) => ({
    queryKey: ['worklog-sync', 'runs', id],
    queryFn: () =>
      Promise.resolve({
        ...RUNS[0]!,
        id,
        items: [
          {
            kind: 'conflict',
            issue_key: 'ABC-1',
            remote_worklog_id: 99,
            entry_id: 42,
            day: '2026-07-10',
            author: 'admin',
            reason: 'both changed',
            payload: null,
            created_at: '2026-07-10T08:00:00+00:00',
          },
        ],
      }),
  }),
  syncConflictsQuery: (user?: string) => ({
    queryKey: ['worklog-sync', 'conflicts', { user }],
    queryFn: () => Promise.resolve({ conflicts: [], count: 0 }),
  }),
  resolveConflict: () => Promise.resolve({ resolved: true, action: 'pulled_remote', conflict_id: 1 }),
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

const { default: WorklogSync } = await import('./WorklogSync')

function makeRun(overrides: Partial<SyncRun> = {}): SyncRun {
  return {
    id: 1,
    type: 'verify',
    status: 'completed',
    ticket_system_id: 1,
    triggered_by: 'admin',
    scope: {},
    counters: {},
    started_at: '2026-07-10T09:00:00+00:00',
    finished_at: '2026-07-10T09:01:00+00:00',
    ...overrides,
  }
}

function mockRefs(): void {
  getJson.mockImplementation((path: string) => {
    if (path === '/getTicketSystems') {
      return Promise.resolve([{ ticketSystem: { id: 1, name: 'Jira Cloud', active: true } }])
    }

    return Promise.resolve([])
  })
}

// Pick a ticket system in the trigger form's searchable combobox: the two
// 'Ticket system' comboboxes (trigger + history filter) share a label, so the
// first (region 1 — trigger) is opened, then the seeded option is chosen.
async function pickTriggerTicketSystem(): Promise<void> {
  fireEvent.click(screen.getAllByRole('button', { name: 'Ticket system' })[0]!)
  fireEvent.click(await screen.findByRole('option', { name: 'Jira Cloud' }))
}

// The run a failing sync answers with (#1049).
function failedRun(): SyncRun {
  return makeRun({ status: 'failed', counters: { errors: 1 } })
}

function resultAlert(container: HTMLElement): Element | null {
  return container.querySelector('.sync-result [role="alert"]')
}

// A run request that stays pending until the test settles it, so the state
// between a retry click and its answer can be observed.
function pendingRun(): { request: () => Promise<SyncRun>; settle: (run: SyncRun) => void } {
  let settle: (run: SyncRun) => void = () => {}
  return { request: () => new Promise<SyncRun>((resolve) => (settle = resolve)), settle: (run) => settle(run) }
}

const FULL_ROLES = ['ROLE_USER', 'ROLE_PL', 'ROLE_ADMIN']

afterEach(() => {
  cleanup()
  createSyncRun.mockReset()
  getJson.mockReset()
  updateWorktime.mockReset()
  window.APP_CONFIG!.roles = [...FULL_ROLES]
})

describe('WorklogSync', () => {
  it('names the Personio runs in the history', async () => {
    mockRefs()
    renderWithProviders(() => <WorklogSync />)
    expect(await screen.findByText('Personio export')).toBeInTheDocument()
    expect(screen.getByText('Personio import')).toBeInTheDocument()
  })

  it('lists recent runs and triggers a new run', async () => {
    mockRefs()
    createSyncRun.mockResolvedValue(makeRun({ status: 'completed', counters: { created: 2 } }))
    const { container, queryClient } = renderWithProviders(() => <WorklogSync />)
    const invalidate = vi.spyOn(queryClient, 'invalidateQueries')

    // Run history renders the seeded runs (both status badges appear).
    await waitFor(() => expect(screen.getByRole('table')).toBeInTheDocument())
    expect(screen.getByText('Completed')).toBeInTheDocument()
    expect(screen.getByText('Failed')).toBeInTheDocument()

    // Pick a ticket system in the trigger combobox, then trigger a run.
    await pickTriggerTicketSystem()
    fireEvent.click(screen.getByRole('button', { name: 'Trigger a run' }))

    await waitFor(() => expect(createSyncRun).toHaveBeenCalledTimes(1))
    expect(createSyncRun).toHaveBeenLastCalledWith(
      expect.objectContaining({ type: 'verify', ticket_system_id: 1, dry_run: true }),
    )
    // The returned run's summary + a success status appear; runs are invalidated.
    // (Each SearchableSelect carries its own aria-live status region, so scope to
    // the trigger form's success status paragraph rather than role='status'.)
    await waitFor(() => expect(screen.getByText('Created')).toBeInTheDocument())
    expect(container.querySelector('.form-status.is-ok')).toBeInTheDocument()
    expect(invalidate).toHaveBeenCalledWith({ queryKey: ['worklog-sync', 'runs'] })
    // The default trigger is a dry run — it writes nothing, so the worklog grid
    // and the header totals must not refresh (#620).
    expect(invalidate).not.toHaveBeenCalledWith({ queryKey: ['tracking-entries'] })
    expect(updateWorktime).not.toHaveBeenCalled()

    expect(await axe(container)).toHaveNoViolations()
  })

  it('refreshes the worklog and header totals after a real (non-dry) run', async () => {
    mockRefs()
    createSyncRun.mockResolvedValue(makeRun({ type: 'import', counters: { created: 1 } }))
    const { queryClient } = renderWithProviders(() => <WorklogSync />)
    const invalidate = vi.spyOn(queryClient, 'invalidateQueries')

    await pickTriggerTicketSystem()
    fireEvent.click(screen.getByLabelText('Dry run')) // uncheck → a real run
    fireEvent.click(screen.getByRole('button', { name: 'Trigger a run' }))

    await waitFor(() => expect(createSyncRun).toHaveBeenCalledTimes(1))
    expect(createSyncRun).toHaveBeenLastCalledWith(expect.objectContaining({ dry_run: false }))
    // A real run can create/change entries: the worklog grid and the header
    // day/week/month totals refresh (#620).
    await waitFor(() => expect(updateWorktime).toHaveBeenCalledTimes(1))
    expect(invalidate).toHaveBeenCalledWith({ queryKey: ['tracking-entries'] })
  })

  it('maps a picked user id back to its username in the trigger payload', async () => {
    // The users picker is a relation combobox over ids, but the API targets users
    // by username — the payload must still carry the name the old <select> sent.
    getJson.mockImplementation((path: string) => {
      if (path === '/getTicketSystems') {
        return Promise.resolve([{ ticketSystem: { id: 1, name: 'Jira Cloud', active: true } }])
      }
      if (path === '/getAllUsers') {
        return Promise.resolve([{ user: { id: 7, username: 'alice' } }])
      }

      return Promise.resolve([])
    })
    createSyncRun.mockResolvedValue(makeRun())
    renderWithProviders(() => <WorklogSync />)

    await pickTriggerTicketSystem()
    // Open the users multi-combobox (▾), filter, pick alice. Ark applies the
    // selection asynchronously, so wait for its chip before triggering.
    fireEvent.click(screen.getByRole('button', { name: 'Users' }))
    fireEvent.input(screen.getByRole('combobox', { name: 'Users' }), { target: { value: 'ali' } })
    fireEvent.click(await screen.findByRole('option', { name: 'alice' }))
    // Users is multi-select, so alice shows as a removable chip (listitem). The
    // single-select trigger ticket system shows its value IN the input, not as a chip,
    // so the alice chip is the listitem to assert on.
    await waitFor(() => expect(screen.getAllByRole('listitem').some((li) => li.textContent?.includes('alice'))).toBe(true))
    fireEvent.click(screen.getByRole('button', { name: 'Trigger a run' }))

    await waitFor(() => expect(createSyncRun).toHaveBeenCalledTimes(1))
    expect(createSyncRun).toHaveBeenLastCalledWith(expect.objectContaining({ users: ['alice'] }))
  })

  it('loads a run detail (with items) when a run is opened', async () => {
    mockRefs()
    renderWithProviders(() => <WorklogSync />)

    await waitFor(() => expect(screen.getByRole('table')).toBeInTheDocument())
    // Open the first run's detail — its provenance items load.
    fireEvent.click(screen.getAllByRole('button', { name: /Show run details/ })[0]!)
    await waitFor(() => expect(screen.getByText('both changed')).toBeInTheDocument())
    expect(screen.getByText('ABC-1')).toBeInTheDocument()
  })

  it('names the opened run in a heading above its detail (#1095)', async () => {
    mockRefs()
    renderWithProviders(() => <WorklogSync />)

    await waitFor(() => expect(screen.getByRole('table')).toBeInTheDocument())
    fireEvent.click(screen.getAllByRole('button', { name: /Show run details/ })[0]!)

    const started = new Date('2026-07-10T08:00:00+00:00').toLocaleString()
    expect(await screen.findByRole('heading', { level: 3, name: `“Import” run of ${started}` })).toBeInTheDocument()
  })

  it('labels the changes of a listed run like the detail does, not with raw keys (#1095)', async () => {
    mockRefs()
    renderWithProviders(() => <WorklogSync />)

    expect(await screen.findByText('Transferred to Jira 5 · Failed 2')).toBeInTheDocument()
    expect(screen.getByText('Created 3')).toBeInTheDocument()
    expect(screen.queryByText(/pushed: 5/)).not.toBeInTheDocument()
  })

  it('surfaces a trigger failure as an alert', async () => {
    mockRefs()
    createSyncRun.mockRejectedValue(new Error('Jira unreachable'))
    const { container } = renderWithProviders(() => <WorklogSync />)

    await pickTriggerTicketSystem()
    fireEvent.click(screen.getByRole('button', { name: 'Trigger a run' }))

    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Jira unreachable'))
    // No success status paragraph on failure (SearchableSelects keep their own
    // aria-live status regions, so target the trigger form's success class).
    expect(container.querySelector('.form-status.is-ok')).not.toBeInTheDocument()
  })

  it.each(['From', 'To'])('names the %s date field by its label alone, with the date format as its description', (label) => {
    mockRefs()
    renderWithProviders(() => <WorklogSync />)

    // The format hint is the description, not part of the name (#1091).
    expect(screen.getByRole('textbox', { name: label })).toHaveAccessibleDescription(dateFormatPlaceholder())
    // jsdom leaves a button inside the <label> out of the name; Chromium adds its
    // aria-label ("From Open calendar"), so the calendar trigger must sit outside.
    expect((screen.getByRole('textbox', { name: label }) as HTMLInputElement).labels?.[0]?.querySelector('button')).toBeNull()
  })

  it('shows a run that ended failed as an alert, not as a success status (#1049)', async () => {
    mockRefs()
    createSyncRun.mockResolvedValue(failedRun())
    const { container } = renderWithProviders(() => <WorklogSync />)

    await pickTriggerTicketSystem()
    fireEvent.click(screen.getByRole('button', { name: 'Trigger a run' }))

    await waitFor(() => expect(container.querySelector('.sync-result .form-status')).toBeInTheDocument())
    const status = container.querySelector('.sync-result .form-status')
    expect(status).toHaveTextContent('Failed')
    expect(status).toHaveClass('is-error')
    expect(status).toHaveAttribute('role', 'alert')
    expect(container.querySelector('.form-status.is-ok')).not.toBeInTheDocument()
    // The status is said once: no second badge in the summary below it (#1095).
    expect(container.querySelector('.sync-result .sync-status')).not.toBeInTheDocument()
  })

  it('lists a run that completed with item errors with a warning badge naming the error count (#1095)', async () => {
    mockRefs()
    renderWithProviders(() => <WorklogSync />)

    const badge = await screen.findByText('Completed with errors — failed: 2')
    expect(badge).toHaveClass('sync-status', 'is-completed_with_errors')
  })

  it('shows a run that completed with item errors as a warning naming the error count, not as a success (#1095)', async () => {
    mockRefs()
    createSyncRun.mockResolvedValue(makeRun({ status: 'completed_with_errors', counters: { created: 2, errors: 3 } }))
    const { container } = renderWithProviders(() => <WorklogSync />)

    await pickTriggerTicketSystem()
    fireEvent.click(screen.getByRole('button', { name: 'Trigger a run' }))

    await waitFor(() => expect(container.querySelector('.sync-result .form-status')).toBeInTheDocument())
    const status = container.querySelector('.sync-result .form-status')
    expect(status).toHaveTextContent('Completed with errors — failed: 3')
    expect(status).toHaveClass('is-warning')
    expect(status).not.toHaveClass('is-error')
    expect(status).toHaveAttribute('role', 'alert')
    expect(container.querySelector('.form-status.is-ok')).not.toBeInTheDocument()

    expect(await axe(container)).toHaveNoViolations()
  })

  it('re-mounts the failed-run alert on a retry so a second identical failure is announced again', async () => {
    mockRefs()
    const retry = pendingRun()
    createSyncRun.mockResolvedValueOnce(failedRun()).mockImplementationOnce(retry.request)
    const { container } = renderWithProviders(() => <WorklogSync />)

    await pickTriggerTicketSystem()
    fireEvent.click(screen.getByRole('button', { name: 'Trigger a run' }))
    await waitFor(() => expect(resultAlert(container)).toBeInTheDocument())
    const firstAlert = resultAlert(container)

    // While the retry is pending, the old alert is gone: a live region that only
    // stays in the DOM with the same text is not announced a second time.
    fireEvent.click(screen.getByRole('button', { name: 'Trigger a run' }))
    await waitFor(() => expect(createSyncRun).toHaveBeenCalledTimes(2))
    expect(resultAlert(container)).not.toBeInTheDocument()

    retry.settle(failedRun())
    await waitFor(() => expect(resultAlert(container)).toBeInTheDocument())
    expect(resultAlert(container)).not.toBe(firstAlert)
  })

  it('does not expose the sync area to a non-admin', () => {
    mockRefs()
    window.APP_CONFIG!.roles = ['ROLE_USER']
    renderWithProviders(() => <WorklogSync />)

    expect(screen.queryByText('Trigger a run')).not.toBeInTheDocument()
    expect(screen.queryByRole('table')).not.toBeInTheDocument()
  })
})

describe('WorklogSync while a run starts', () => {
  it('keeps the trigger focusable and ignores a second click', async () => {
    mockRefs()
    createSyncRun.mockReturnValue(never())
    renderWithProviders(() => <WorklogSync />)
    await pickTriggerTicketSystem()
    const trigger = screen.getByRole('button', { name: 'Trigger a run' })
    fireEvent.click(trigger)

    await waitFor(() => expectBusyButtonKeepsFocus(trigger))
    fireEvent.click(trigger)
    expect(createSyncRun).toHaveBeenCalledTimes(1)
  })
})
