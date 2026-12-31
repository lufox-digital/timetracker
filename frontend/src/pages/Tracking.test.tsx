/*
 * Copyright (c) 2026 Lufox DTT GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { cleanup, fireEvent, screen, waitFor, within } from '@solidjs/testing-library'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { axe } from 'vitest-axe'

import { setDateFormat } from '../lib/dateFormat'
import { m } from '../paraglide/messages.js'
import { createTestQueryClient, renderWithProviders } from '../test/renderWithProviders'
import Tracking from './Tracking'

const getJson = vi.fn()
const postJson = vi.fn()
const postForm = vi.fn()
const getFile = vi.fn()

vi.mock('../api/client', () => ({
  SessionExpiredError: class extends Error {},
  ApiError: class extends Error {},
  ValidationError: class extends Error {},
  apiErrorMessage: (error: unknown, fallback: string) => (error instanceof Error ? error.message : fallback),
  getJson: (...args: unknown[]) => getJson(...args),
  postJson: (...args: unknown[]) => postJson(...args),
  postForm: (...args: unknown[]) => postForm(...args),
  getFile: (...args: unknown[]) => getFile(...args),
}))

// Single source for the grid's GET endpoints; each test supplies only the data
// it cares about (the rest default to empty) — keeps the mocks duplication-free.
interface MockData {
  entries?: unknown[]
  customers?: unknown[]
  projects?: unknown[]
  activities?: unknown[]
  ticketSystems?: unknown[]
  summary?: unknown
}

function mockTracking(data: MockData): void {
  getJson.mockImplementation((path: string) => {
    if (path.startsWith('/getData/days/')) {
      return Promise.resolve(data.entries ?? [])
    }
    if (/^\/api\/v2\/entries\/\d+\/summary$/.test(path)) {
      return Promise.resolve(data.summary ?? {})
    }
    switch (path) {
      case '/getCustomers':
        return Promise.resolve(data.customers ?? [])
      case '/getAllProjects':
        return Promise.resolve(data.projects ?? [])
      case '/getActivities':
        return Promise.resolve(data.activities ?? [])
      case '/getTicketSystems':
        return Promise.resolve(data.ticketSystems ?? [])
      default:
        return Promise.resolve([])
    }
  })
}

const DEFAULT_ENTRY = {
  id: 1, date: '16/06/2026', start: '09:00', end: '10:30', user: 3,
  customer: 1, project: 4, activity: 5, description: 'Work', ticket: 'ABC-1',
  duration: '1:30', durationMinutes: 90, class: 8, worklog: null, extTicket: null,
}

// mockApi with a custom entries list (the customer/project/activity seed is shared).
function mockApiWith(entries: unknown[]): void {
  mockTracking({
    entries,
    customers: [{ customer: { id: 1, name: 'ACME' } }],
    projects: [{ project: { id: 4, name: 'Site' } }],
    activities: [{ activity: { id: 5, name: 'Dev' } }],
  })
}

function mockApi(): void {
  mockApiWith([{ entry: DEFAULT_ENTRY }])
}

// The existing cases document the FLAT grid — every column on every row. The
// grouped view is a different presentation with its own cases below, so the
// default is pinned here rather than each test carrying the assumption.
beforeEach(() => {
  localStorage.setItem('tt-worklog-view', 'flat')
})

function renderTracking() {
  return renderWithProviders(() => <Tracking />)
}

// d/m/Y for a Date — the grid's row date format (the clock is frozen in
// beforeEach, so "today"/"tomorrow" are deterministic).
function dmy(date: Date): string {
  return `${String(date.getDate()).padStart(2, '0')}/${String(date.getMonth() + 1).padStart(2, '0')}/${date.getFullYear()}`
}
const todayDmy = (): string => dmy(new Date())
const tomorrowDmy = (): string => dmy(new Date(Date.now() + 24 * 60 * 60 * 1000))

beforeEach(() => {
  setDateFormat({ mode: 'iso', pattern: 'DD.MM.YYYY' })
  // Freeze the clock (Date only — leave setTimeout/Interval real so waitFor still
  // polls) to noon on the seeded test date. Several toolbar actions read the wall
  // clock — Prolong sets the entry's end to "now" and aborts when now precedes the
  // entry's start — so without a fixed clock the suite fails whenever it runs before
  // the fixture's start time (e.g. an early-morning CI run). Noon keeps every seeded
  // entry in the past.
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(new Date('2024-01-15T12:00:00'))
})

afterEach(() => {
  cleanup() // unmount even after a throwing test, so a body-portalled combobox + body-inert can't leak into the next test
  setDateFormat({ mode: 'iso', pattern: 'DD.MM.YYYY' })
  // The day range now persists to localStorage — clear it so a range change in
  // one test doesn't leak into the next (which expects the DEFAULT_DAYS range).
  localStorage.clear()
  getJson.mockReset()
  postJson.mockReset()
  postForm.mockReset()
  vi.restoreAllMocks()
  vi.useRealTimers()
})

// One entry, one customer and project, two activities: the seed the activity-picker
// Tab cases share.
function mockTwoActivities(): void {
  mockTracking({
    entries: [{ entry: DEFAULT_ENTRY }],
    customers: [{ customer: { id: 1, name: 'ACME' } }],
    projects: [{ project: { id: 4, name: 'Site' } }],
    activities: [{ activity: { id: 5, name: 'Dev' } }, { activity: { id: 6, name: 'QA' } }],
  })
  postJson.mockResolvedValue({})
}

// With a select's picker open, filter it to `name`, wait until that option is the
// highlighted one, and hand back the search input.
async function highlightActivity(name: string): Promise<HTMLInputElement> {
  await waitFor(() => expect(document.querySelectorAll('.combobox-content .combobox-item').length).toBeGreaterThan(0))
  const combo = document.querySelector<HTMLInputElement>('.combobox-input')!
  fireEvent.input(combo, { target: { value: name } })
  await waitFor(() => expect(document.querySelector('.combobox-item[data-highlighted]')?.textContent).toContain(name))

  return combo
}

const saveCalls = (): unknown[][] => postJson.mock.calls.filter((args) => args[0] === '/tracking/save')

// The description editor of the seeded entry's row is open.
function expectDescriptionEditor(container: HTMLElement): Promise<void> {
  return waitFor(() => {
    const descCell = container.querySelector<HTMLElement>('td[data-row-id="1"][data-col-key="description"]')
    expect(descCell?.querySelector('input')).not.toBeNull()
  })
}

// Move the keyboard cursor to the Nth body row (0-based) so the active-row
// (aria-current) toolbar actions target it. gridNav sets aria-current on focus,
// then each ArrowDown advances one row.
function focusBodyRow(container: HTMLElement, index: number): void {
  const firstCell = container.querySelector<HTMLElement>('tbody td[data-row-id]')
  if (firstCell === null) {
    throw new Error('no body cell')
  }
  firstCell.focus()
  // gridNav moves focus to the new cell on each step, so fire on whatever cell
  // currently holds focus (not always the first one).
  for (let i = 0; i < index; i += 1) {
    fireEvent.keyDown(document.activeElement ?? firstCell, { key: 'ArrowDown' })
  }
}

// Open the inline editor on a column's first cell and return its control.
function editCell(container: HTMLElement, colKey: string): HTMLInputElement {
  const cell = container.querySelector<HTMLElement>(`td[data-col-key="${colKey}"]`)
  if (cell === null) {
    throw new Error(`no cell for ${colKey}`)
  }
  cell.focus()
  fireEvent.keyDown(cell, { key: 'Enter' })
  // The editor's input is in the cell (text / multi-select) or body-portalled in the
  // combobox popup (single-select search field lives at the top of the dropdown).
  const control = cell.querySelector<HTMLInputElement>('input, select')
    ?? document.querySelector<HTMLInputElement>('.combobox-input')
  if (control === null) {
    throw new Error(`no editor for ${colKey}`)
  }

  return control
}

// Renders entry 1 at version 4, whose saves are refused as changed elsewhere,
// and counts the fetches of the list from then on.
async function renderRefusedAsChangedElsewhere() {
  mockApiWith([{ entry: { ...DEFAULT_ENTRY, version: 4 } }])
  const { ApiError } = await import('../api/client')
  postJson.mockRejectedValue(Object.assign(new ApiError(409, 'Changed elsewhere.'), { status: 409, message: 'Changed elsewhere.' }))
  const view = renderTracking()
  await waitFor(() => expect(view.getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())
  const listFetches = (): number => getJson.mock.calls.filter((args) => String(args[0]).startsWith('/getData/days/')).length

  return { ...view, listFetches, before: listFetches() }
}

// Changes the ticket of entry 1 to XYZ-9 and waits until its save is sent.
async function saveTicketEdit(container: HTMLElement): Promise<void> {
  const editor = editCell(container, 'ticket')
  fireEvent.input(editor, { target: { value: 'xyz-9' } })
  fireEvent.keyDown(editor, { key: 'Enter' })
  await waitFor(() => expect(postJson).toHaveBeenCalledTimes(1))
}

describe('Tracking (Worklog grid)', () => {
  it('renders recent entries with resolved relation names and the server duration', async () => {
    mockApi()
    const { getByRole, unmount } = renderTracking()

    // The customer cell resolves the id (1) to its name once /getCustomers loads.
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())
    expect(getByRole('gridcell', { name: 'Site' })).toBeInTheDocument()
    expect(getByRole('gridcell', { name: 'Dev' })).toBeInTheDocument()
    expect(getByRole('gridcell', { name: 'Work' })).toBeInTheDocument()
    expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument()
    // duration is server-derived, shown verbatim.
    expect(getByRole('gridcell', { name: '1:30' })).toBeInTheDocument()

    unmount()
  })

  it('badges an agent-source / estimated entry in the description cell, and not a plain human row (ADR-025)', async () => {
    mockApiWith([
      { entry: { ...DEFAULT_ENTRY, id: 1, start: '09:00', end: '10:00', description: 'Agent work', source: 'agent', estimated: true } },
      { entry: { ...DEFAULT_ENTRY, id: 2, start: '11:00', end: '12:00', description: 'Human work', source: 'human', estimated: false } },
    ])
    const { getByText, container, unmount } = renderTracking()

    await waitFor(() => expect(getByText('Agent work')).toBeInTheDocument())
    // The agent row carries both badges; the plain human row carries none.
    const badges = [...container.querySelectorAll('.entry-badge')].map((el) => el.className)
    expect(badges.some((c) => c.includes('is-agent'))).toBe(true)
    expect(badges.some((c) => c.includes('is-estimated'))).toBe(true)
    // Exactly two badges total (agent + estimated), both on the one agent row —
    // the human row adds none.
    expect(badges).toHaveLength(2)

    unmount()
  })

  it('derives day-break/pause/overlap row cues from the displayed entries, not the stored class', async () => {
    // All rows carry class:0 — the cue must come from the (day, start, end)
    // ordering, so it is correct for seed/future data the save flow never touched.
    mockTracking({
      entries: [
        { entry: { ...DEFAULT_ENTRY, id: 1, date: '15/01/2024', start: '08:00', end: '09:00', description: 'First', class: 0 } },
        { entry: { ...DEFAULT_ENTRY, id: 2, date: '15/01/2024', start: '10:00', end: '11:00', description: 'Gap', class: 0 } },
        { entry: { ...DEFAULT_ENTRY, id: 3, date: '15/01/2024', start: '10:30', end: '12:00', description: 'Clash', class: 0 } },
      ],
      customers: [{ customer: { id: 1, name: 'ACME' } }],
      projects: [{ project: { id: 4, name: 'Site' } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    const { container, getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'First' })).toBeInTheDocument())

    const rowOf = (id: number): Element | null => container.querySelector(`td[data-row-id="${id}"]`)?.closest('tr') ?? null
    expect(rowOf(1)?.classList.contains('is-daybreak')).toBe(true) // earliest entry of the day
    expect(rowOf(2)?.classList.contains('is-pause')).toBe(true) // 10:00 > previous end 09:00
    expect(rowOf(3)?.classList.contains('is-overlap')).toBe(true) // 10:30 < previous end 11:00

    unmount()
  })

  it('derives row cues from human entries only, so an agent twin never marks a pause or overlap (ADR-025 §6)', async () => {
    // Mirrors DayClassService::recalculate, which reads the human day shape only:
    // an agent entry running in parallel is expected overlap, not a clash, and
    // must neither take the day break nor shift the previous-end baseline.
    mockTracking({
      entries: [
        { entry: { ...DEFAULT_ENTRY, id: 1, date: '15/01/2024', start: '07:30', end: '09:30', description: 'EarlyAgent', class: 0, source: 'agent', estimated: false } },
        { entry: { ...DEFAULT_ENTRY, id: 2, date: '15/01/2024', start: '08:00', end: '08:30', description: 'HumanFirst', class: 0, source: 'human', estimated: true } },
        { entry: { ...DEFAULT_ENTRY, id: 3, date: '15/01/2024', start: '08:00', end: '10:00', description: 'AgentTwin', class: 0, source: 'agent', estimated: false } },
        { entry: { ...DEFAULT_ENTRY, id: 4, date: '15/01/2024', start: '08:30', end: '09:00', description: 'HumanNext', class: 0, source: 'human', estimated: true } },
        { entry: { ...DEFAULT_ENTRY, id: 5, date: '15/01/2024', start: '08:45', end: '09:15', description: 'HumanClash', class: 0, source: 'human', estimated: false } },
      ],
      customers: [{ customer: { id: 1, name: 'ACME' } }],
      projects: [{ project: { id: 4, name: 'Site' } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    const { container, getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'HumanClash' })).toBeInTheDocument())

    const rowOf = (id: number): Element | null => container.querySelector(`td[data-row-id="${id}"]`)?.closest('tr') ?? null
    const cues = ['is-daybreak', 'is-pause', 'is-overlap']
    const hasAnyCue = (id: number): boolean => cues.some((cue) => rowOf(id)?.classList.contains(cue) === true)
    // Agent rows carry no cue at all.
    expect(hasAnyCue(1)).toBe(false)
    expect(hasAnyCue(3)).toBe(false)
    // The earliest HUMAN entry is the day break, even though an agent started earlier.
    expect(rowOf(2)?.classList.contains('is-daybreak')).toBe(true)
    // 08:30 starts exactly at the previous human end (08:30) — plain, although the
    // agent twin in between ran until 10:00.
    expect(hasAnyCue(4)).toBe(false)
    // A real human/human clash still reads as an overlap.
    expect(rowOf(5)?.classList.contains('is-overlap')).toBe(true)

    unmount()
  })

  it('marks future entries and inserts a labeled divider above the today/past block', async () => {
    // Frozen clock is 2024-01-15 (test setup); with show_future the list mixes a
    // 2026 (future) day above the 2024 (today) day.
    window.APP_CONFIG!.showFuture = true
    try {
      mockTracking({
        entries: [
          { entry: { ...DEFAULT_ENTRY, id: 1, date: '15/01/2024', start: '09:00', end: '10:00', description: 'Today', class: 0 } },
          { entry: { ...DEFAULT_ENTRY, id: 2, date: '20/06/2026', start: '09:00', end: '10:00', description: 'Ahead', class: 0 } },
        ],
        customers: [{ customer: { id: 1, name: 'ACME' } }],
        projects: [{ project: { id: 4, name: 'Site' } }],
        activities: [{ activity: { id: 5, name: 'Dev' } }],
      })
      const { container, getByRole, unmount } = renderTracking()
      await waitFor(() => expect(getByRole('gridcell', { name: 'Ahead' })).toBeInTheDocument())

      const rowOf = (id: number): Element | null => container.querySelector(`td[data-row-id="${id}"]`)?.closest('tr') ?? null
      expect(rowOf(2)?.classList.contains('is-future')).toBe(true) // 2026 > today
      expect(rowOf(1)?.classList.contains('is-future')).toBe(false) // today
      const divider = container.querySelector('tr.tracking-divider')
      expect(divider).not.toBeNull()
      expect(divider?.textContent).toBe('Future')
      // The band stays in the a11y tree so its label reaches screen readers.
      expect(divider?.getAttribute('aria-hidden')).not.toBe('true')
      // The divider renders directly above the first today/past row.
      expect(divider?.nextElementSibling).toBe(rowOf(1))

      unmount()
    } finally {
      window.APP_CONFIG!.showFuture = false
    }
  })

  it('does not mark a same-day row as a pause when an adjacent entry has no end time', async () => {
    // A blank previous end must not turn the next same-day row into a false
    // pause (mirrors the backend, which skips the comparison when a time is missing).
    mockTracking({
      entries: [
        { entry: { ...DEFAULT_ENTRY, id: 1, date: '15/01/2024', start: '08:00', end: '', description: 'NoEnd', class: 0 } },
        { entry: { ...DEFAULT_ENTRY, id: 2, date: '15/01/2024', start: '09:00', end: '10:00', description: 'After', class: 0 } },
      ],
      customers: [{ customer: { id: 1, name: 'ACME' } }],
      projects: [{ project: { id: 4, name: 'Site' } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    const { container, getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'After' })).toBeInTheDocument())

    const rowOf = (id: number): Element | null => container.querySelector(`td[data-row-id="${id}"]`)?.closest('tr') ?? null
    expect(rowOf(1)?.classList.contains('is-daybreak')).toBe(true) // first of the day
    expect(rowOf(2)?.classList.contains('is-pause')).toBe(false) // blank previous end → not a pause
    expect(rowOf(2)?.classList.contains('is-overlap')).toBe(false)

    unmount()
  })

  it('detects future entries given already-ISO dates too', async () => {
    window.APP_CONFIG!.showFuture = true
    try {
      mockTracking({
        entries: [
          { entry: { ...DEFAULT_ENTRY, id: 1, date: '2026-06-20', start: '09:00', end: '10:00', description: 'IsoAhead', class: 0 } },
        ],
        customers: [{ customer: { id: 1, name: 'ACME' } }],
        projects: [{ project: { id: 4, name: 'Site' } }],
        activities: [{ activity: { id: 5, name: 'Dev' } }],
      })
      const { container, getByRole, unmount } = renderTracking()
      await waitFor(() => expect(getByRole('gridcell', { name: 'IsoAhead' })).toBeInTheDocument())

      const rowOf = (id: number): Element | null => container.querySelector(`td[data-row-id="${id}"]`)?.closest('tr') ?? null
      expect(rowOf(1)?.classList.contains('is-future')).toBe(true) // 2026-06-20 (ISO) > frozen today

      unmount()
    } finally {
      window.APP_CONFIG!.showFuture = false
    }
  })

  it('refetches via /getData/days/{N} when the range changes', async () => {
    mockApi()
    const { getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Work' })).toBeInTheDocument())

    fireEvent.change(getByRole('combobox'), { target: { value: '7' } })

    await waitFor(() => expect(getJson).toHaveBeenCalledWith('/getData/days/7'))

    unmount()
  })

  it('opens the preset menu from the field itself and applies a pick', async () => {
    // The field and the menu are one control: there is no separate toggle button,
    // so a press in the field has to open the presets or they are unreachable by
    // mouse.
    mockApi()
    const { getByRole, queryByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Work' })).toBeInTheDocument())

    expect(queryByRole('button', { name: /Letzte 7 Tage|Last 7 days/ })).toBeNull()

    fireEvent.pointerDown(getByRole('combobox'))

    // The panel is positioned on the next frame (it is fixed, to escape the
    // sidebar rail), and stays visibility:hidden until then.
    const preset = await waitFor(() => getByRole('button', { name: /Letzte 7 Tage|Last 7 days/ }))
    fireEvent.click(preset)

    await waitFor(() => expect(getJson).toHaveBeenCalledWith('/getData/days/7'))
    expect((getByRole('combobox') as HTMLInputElement).value).toBe('7')

    unmount()
  })

  it('accepts a freetext (non-preset) day range and refetches it', async () => {
    mockApi()
    const { getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Work' })).toBeInTheDocument())

    fireEvent.change(getByRole('combobox'), { target: { value: '14' } })

    await waitFor(() => expect(getJson).toHaveBeenCalledWith('/getData/days/14'))

    unmount()
  })

  it('clamps an out-of-range day entry to a year and re-syncs the field', async () => {
    mockApi()
    const { getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Work' })).toBeInTheDocument())

    const combo = getByRole('combobox') as HTMLInputElement
    fireEvent.change(combo, { target: { value: '9999' } })

    await waitFor(() => expect(getJson).toHaveBeenCalledWith('/getData/days/366'))
    expect(combo.value).toBe('366')

    unmount()
  })

  it('has no automatically detectable accessibility violations', async () => {
    mockApi()
    const { container, getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Work' })).toBeInTheDocument())

    expect(await axe(container)).toHaveNoViolations()

    unmount()
  })

  it('auto-saves the whole entry to /tracking/save on commit when the row is complete', async () => {
    mockApi() // DEFAULT_ENTRY has every required field → editing it keeps it complete
    postJson.mockResolvedValue({})
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    const editor = editCell(container, 'ticket')
    fireEvent.input(editor, { target: { value: 'xyz-9' } })
    fireEvent.keyDown(editor, { key: 'Enter' }) // commit → row complete → auto-save

    // Saved on commit — no need to leave the row.
    await waitFor(() =>
      expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({
        id: 1, ticket: 'XYZ-9', date: '2026-06-16', start: '09:00', end: '10:30', customer: 1, project: 4, activity: 5,
      })),
    )

    unmount()
  })

  // Optimistic locking (#1118): the save names the version of the entry it was
  // edited from, so the server can refuse it once the entry changed elsewhere.
  it('sends the version of the listed entry with its save', async () => {
    mockApiWith([{ entry: { ...DEFAULT_ENTRY, version: 4 } }])
    postJson.mockResolvedValue({})
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    const editor = editCell(container, 'ticket')
    fireEvent.input(editor, { target: { value: 'xyz-9' } })
    fireEvent.keyDown(editor, { key: 'Enter' })

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ id: 1, version: 4, ticket: 'XYZ-9' })))
    unmount()
  })

  // A save refused as changed elsewhere keeps the edit and shows why; the list
  // is fetched again, so a reset of the row shows what the server holds now.
  it('refetches the list when a save is refused as changed elsewhere, and keeps the edit', async () => {
    const { getByRole, container, unmount, listFetches, before } = await renderRefusedAsChangedElsewhere()
    // Another tab saved the entry meanwhile: the refetch shows its newer version.
    mockApiWith([{ entry: { ...DEFAULT_ENTRY, version: 5, description: 'Newer' } }])

    const editor = editCell(container, 'ticket')
    fireEvent.input(editor, { target: { value: 'xyz-9' } })
    fireEvent.keyDown(editor, { key: 'Enter' })

    await waitFor(() => expect(container.textContent).toContain('Changed elsewhere.'))
    await waitFor(() => expect(listFetches()).toBeGreaterThan(before))
    expect(container.querySelector('td[data-row-id="1"][data-col-key="ticket"]')?.textContent?.toUpperCase()).toContain('XYZ-9')

    // Prolong folds the kept edit in, so it still names the version the edit
    // started from: the newer entry is not overwritten by the old edit.
    fireEvent.click(getByRole('button', { name: 'Prolong' }))
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(2))
    expect(postJson).toHaveBeenLastCalledWith('/tracking/save', expect.objectContaining({ id: 1, version: 4, ticket: 'XYZ-9' }))
    unmount()
  })

  // A Prolong while the auto-save of the same row runs would name the version
  // that save is about to replace, and one of the two would be refused as
  // changed elsewhere: Prolong waits for the save and names its version.
  it('sends a prolong after the running save of the row, with the version that save returned', async () => {
    mockApiWith([{ entry: { ...DEFAULT_ENTRY, version: 4 } }])
    let finishSave: () => void = () => undefined
    postJson.mockImplementationOnce(() => new Promise((resolve) => {
      finishSave = () => {
        mockApiWith([{ entry: { ...DEFAULT_ENTRY, ticket: 'XYZ-9', version: 5 } }])
        resolve({ result: { ...DEFAULT_ENTRY, date: '2026-06-16', ticket: 'XYZ-9', version: 5 } })
      }
    }))
    postJson.mockResolvedValue({ result: { ...DEFAULT_ENTRY, date: '2026-06-16', ticket: 'XYZ-9', end: '12:00', version: 6 } })
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    await saveTicketEdit(container)
    fireEvent.click(getByRole('button', { name: 'Prolong' }))
    await new Promise((resolve) => setTimeout(resolve, 50))
    expect(postJson).toHaveBeenCalledTimes(1)

    finishSave()
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(2))
    expect(postJson).toHaveBeenLastCalledWith('/tracking/save', expect.objectContaining({ id: 1, version: 5, ticket: 'XYZ-9', end: '12:00' }))
    unmount()
  })

  // Alt+P prolongs the entry that is latest. When the running save of that row
  // moves it below another entry (an older date), Prolong would set today's time
  // as the end of an older entry: it says so and leaves the row as it is.
  it('stops an Alt+P whose entry is no longer the latest once the save of the row it waited for is done', async () => {
    const other = { entry: { ...DEFAULT_ENTRY, id: 2, date: '15/06/2026', ticket: 'DEF-2', description: 'Other' } }
    mockApiWith([{ entry: { ...DEFAULT_ENTRY, version: 4 } }, other])
    let finishSave: () => void = () => undefined
    postJson.mockImplementationOnce(() => new Promise((resolve) => {
      finishSave = () => {
        mockApiWith([other, { entry: { ...DEFAULT_ENTRY, date: '14/06/2026', ticket: 'XYZ-9', version: 5 } }])
        resolve({ result: { ...DEFAULT_ENTRY, date: '2026-06-14', ticket: 'XYZ-9', version: 5 } })
      }
    }))
    postJson.mockResolvedValue({ result: { ...DEFAULT_ENTRY, date: '2026-06-14', ticket: 'XYZ-9', end: '12:00', version: 6 } })
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    await saveTicketEdit(container)
    fireEvent.keyDown(document, { key: 'p', altKey: true })
    finishSave()

    await waitFor(() => expect(getByRole('alert')).toHaveTextContent('The latest entry changed while Prolong waited'))
    expect(postJson).toHaveBeenCalledTimes(1)
    unmount()
  })

  // The save of XYZ-9 committed and its answer was lost, while the ticket was set
  // back to ABC-1: the edit back is sent, onto the version the lost save stored.
  it('sends an edit back to the listed value made during a save whose answer was lost', async () => {
    mockApiWith([{ entry: { ...DEFAULT_ENTRY, version: 3 } }])
    const list = getJson.getMockImplementation()
    getJson.mockImplementation((path: string, ...rest: unknown[]) =>
      path === '/tracking/entry/1' ? Promise.resolve({ data: { ...DEFAULT_ENTRY, ticket: 'XYZ-9', version: 4 } }) : list?.(path, ...rest))
    let loseAnswer: () => void = () => undefined
    postJson.mockImplementationOnce(() => new Promise((_resolve, reject) => { loseAnswer = () => reject(new TypeError('Failed to fetch')) }))
    postJson.mockResolvedValue({ result: { ...DEFAULT_ENTRY, version: 5 } })
    const view = renderTracking()
    await waitFor(() => expect(view.getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    let ticket = editCell(view.container, 'ticket')
    fireEvent.input(ticket, { target: { value: 'xyz-9' } })
    fireEvent.keyDown(ticket, { key: 'Enter' })
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(1))
    ticket = editCell(view.container, 'ticket')
    fireEvent.input(ticket, { target: { value: 'abc-1' } })
    fireEvent.keyDown(ticket, { key: 'Enter' })
    loseAnswer()

    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(2))
    expect(postJson).toHaveBeenLastCalledWith('/tracking/save', expect.objectContaining({ id: 1, ticket: 'ABC-1', version: 4 }))
    view.unmount()
  })

  // The server committed a save, and its answer was lost on the way back (a proxy
  // timing out during the Jira sync, a dropped connection). The row still holds the
  // version the save replaced: the grid reads the entry back, and when it holds what
  // was sent, the next save names the stored version instead of being refused.
  async function saveWhoseAnswerIsLost(failure: unknown, stored: Record<string, unknown>) {
    mockApiWith([{ entry: { ...DEFAULT_ENTRY, version: 3 } }])
    const list = getJson.getMockImplementation()
    getJson.mockImplementation((path: string, ...rest: unknown[]) =>
      path === '/tracking/entry/1' ? Promise.resolve({ data: { ...DEFAULT_ENTRY, ...stored } }) : list?.(path, ...rest))
    postJson.mockRejectedValueOnce(failure)
    postJson.mockResolvedValue({ result: { ...DEFAULT_ENTRY, ticket: 'XYZ-9', description: 'Later', version: 5 } })
    const view = renderTracking()
    await waitFor(() => expect(view.getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    const ticket = editCell(view.container, 'ticket')
    fireEvent.input(ticket, { target: { value: 'xyz-9' } })
    fireEvent.keyDown(ticket, { key: 'Enter' })
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(1))
    // The save still counts as failed: whether it committed is not what the user saw.
    await waitFor(() => expect(view.container.textContent).toContain((failure as Error).message))

    const description = editCell(view.container, 'description')
    fireEvent.input(description, { target: { value: 'Later' } })
    fireEvent.keyDown(description, { key: 'Enter' })
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(2))

    return view
  }

  it.each([
    ['a 504 from a proxy', 504],
    ['a 502', 502],
  ])('sends the next save with the stored version after %s answered a committed save', async (_name, status) => {
    const { ApiError } = await import('../api/client')
    const view = await saveWhoseAnswerIsLost(Object.assign(new ApiError(status, 'Gateway Timeout'), { status, message: 'Gateway Timeout' }), { ticket: 'XYZ-9', version: 4 })

    expect(postJson).toHaveBeenLastCalledWith('/tracking/save', expect.objectContaining({ id: 1, version: 4, ticket: 'XYZ-9', description: 'Later' }))
    view.unmount()
  })

  it('sends the next save with the stored version after a committed save lost its connection', async () => {
    const view = await saveWhoseAnswerIsLost(new TypeError('Failed to fetch'), { ticket: 'XYZ-9', version: 4 })

    expect(postJson).toHaveBeenLastCalledWith('/tracking/save', expect.objectContaining({ id: 1, version: 4, ticket: 'XYZ-9', description: 'Later' }))
    view.unmount()
  })

  // Stored content other than what was sent is another writer's: the version that
  // replaced it is not adopted, and the server refuses the next save as before.
  it('keeps the loaded version when the entry read back after a lost answer holds other content', async () => {
    const { ApiError } = await import('../api/client')
    const view = await saveWhoseAnswerIsLost(Object.assign(new ApiError(504, 'Gateway Timeout'), { status: 504, message: 'Gateway Timeout' }), { ticket: 'OTHER-2', version: 4 })

    expect(postJson).toHaveBeenLastCalledWith('/tracking/save', expect.objectContaining({ id: 1, version: 3 }))
    view.unmount()
  })

  // A refusal is an answer: the save did not commit, and nothing is read back.
  it('reads nothing back after a save the server refused', async () => {
    const { ApiError } = await import('../api/client')
    const view = await saveWhoseAnswerIsLost(Object.assign(new ApiError(422, 'Invalid'), { status: 422, message: 'Invalid' }), { ticket: 'XYZ-9', version: 4 })

    expect(getJson.mock.calls.some((args) => args[0] === '/tracking/entry/1')).toBe(false)
    expect(postJson).toHaveBeenLastCalledWith('/tracking/save', expect.objectContaining({ id: 1, version: 3 }))
    view.unmount()
  })

  // Every write of an entry waits for the one before it and names the version
  // that one returned (#1118). A save started while a Prolong of the row runs
  // goes out after it, onto the prolonged row: the end it never touched is the
  // Prolong's, not the one the edit was opened with.
  it('sends a save started during a prolong of the row after it, onto the prolonged row', async () => {
    mockApiWith([{ entry: { ...DEFAULT_ENTRY, version: 4 } }])
    let finishProlong: () => void = () => undefined
    postJson.mockImplementationOnce(() => new Promise((resolve) => {
      finishProlong = () => resolve({ result: { ...DEFAULT_ENTRY, end: '12:00', version: 5 } })
    }))
    postJson.mockResolvedValue({ result: { ...DEFAULT_ENTRY, end: '12:00', ticket: 'XYZ-9', version: 6 } })
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Prolong' }))
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(1))
    const editor = editCell(container, 'ticket')
    fireEvent.input(editor, { target: { value: 'xyz-9' } })
    fireEvent.keyDown(editor, { key: 'Enter' })
    await new Promise((resolve) => setTimeout(resolve, 50))
    expect(postJson).toHaveBeenCalledTimes(1)

    finishProlong()
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(2))
    expect(postJson).toHaveBeenLastCalledWith('/tracking/save', expect.objectContaining({ id: 1, version: 5, ticket: 'XYZ-9', end: '12:00' }))
    unmount()
  })

  // The save sent when the page is left may still run when the user is back:
  // the grid then opens the row as the list held it before that save. A save of
  // it waits for the leave-save and goes out onto the row that save stored.
  it('sends a save of a row whose leave-save still runs after it, onto the row it stored', async () => {
    mockApiWith([{ entry: { ...DEFAULT_ENTRY, version: 4 } }])
    let finishLeave: () => void = () => undefined
    postJson.mockImplementationOnce(() => new Promise((resolve) => {
      finishLeave = () => resolve({ result: { ...DEFAULT_ENTRY, description: 'Left', version: 5 } })
    }))
    postJson.mockResolvedValue({ result: { ...DEFAULT_ENTRY, description: 'Left', ticket: 'XYZ-9', version: 6 } })
    const first = renderTracking()
    await waitFor(() => expect(first.getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())
    fireEvent.input(editCell(first.container, 'description'), { target: { value: 'Left' } })
    first.unmount()
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(1))
    expect(postJson).toHaveBeenLastCalledWith('/tracking/save', expect.objectContaining({ id: 1, version: 4, description: 'Left' }))

    const second = renderWithProviders(() => <Tracking />, { queryClient: first.queryClient })
    await waitFor(() => expect(second.getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())
    const editor = editCell(second.container, 'ticket')
    fireEvent.input(editor, { target: { value: 'xyz-9' } })
    fireEvent.keyDown(editor, { key: 'Enter' })
    await new Promise((resolve) => setTimeout(resolve, 50))
    expect(postJson).toHaveBeenCalledTimes(1)

    finishLeave()
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(2))
    expect(postJson).toHaveBeenLastCalledWith('/tracking/save', expect.objectContaining({ id: 1, version: 5, ticket: 'XYZ-9', description: 'Left' }))
    second.unmount()
  })

  // A cell opened while a Prolong of its row runs keeps its draft when the
  // Prolong is done; an edit made in it is then saved onto the prolonged row.
  it('keeps an edit opened during a prolong of the row and saves it onto the prolonged row', async () => {
    mockApiWith([{ entry: { ...DEFAULT_ENTRY, version: 4 } }])
    let finishProlong: () => void = () => undefined
    postJson.mockImplementationOnce(() => new Promise((resolve) => {
      finishProlong = () => {
        mockApiWith([{ entry: { ...DEFAULT_ENTRY, end: '12:00', version: 5 } }])
        resolve({ result: { ...DEFAULT_ENTRY, end: '12:00', version: 5 } })
      }
    }))
    postJson.mockResolvedValue({ result: { ...DEFAULT_ENTRY, end: '12:00', ticket: 'XYZ-9', version: 6 } })
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Prolong' }))
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(1))
    editCell(container, 'ticket')
    finishProlong()
    await new Promise((resolve) => setTimeout(resolve, 50))
    // The prolonged row is drawn anew, with the cell still open.
    const editor = container.querySelector<HTMLInputElement>('td[data-row-id="1"][data-col-key="ticket"] input')
    expect(editor).not.toBeNull()
    fireEvent.input(editor as HTMLInputElement, { target: { value: 'xyz-9' } })
    fireEvent.keyDown(editor as HTMLInputElement, { key: 'Enter' })

    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(2))
    expect(postJson).toHaveBeenLastCalledWith('/tracking/save', expect.objectContaining({ id: 1, version: 5, ticket: 'XYZ-9', end: '12:00' }))
    unmount()
  })

  it('sends the delete of a row after its running save', async () => {
    mockApiWith([{ entry: { ...DEFAULT_ENTRY, version: 4 } }])
    let finishSave: () => void = () => undefined
    postJson.mockImplementationOnce(() => new Promise((resolve) => {
      finishSave = () => resolve({ result: { ...DEFAULT_ENTRY, ticket: 'XYZ-9', version: 5 } })
    }))
    postForm.mockResolvedValue({ success: true })
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())
    const editor = editCell(container, 'ticket')
    fireEvent.input(editor, { target: { value: 'xyz-9' } })
    fireEvent.keyDown(editor, { key: 'Enter' })
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(1))

    fireEvent.click(getByRole('button', { name: 'Delete' }))
    fireEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Delete' }))
    await new Promise((resolve) => setTimeout(resolve, 50))
    expect(postForm).not.toHaveBeenCalled()

    finishSave()
    await waitFor(() => expect(postForm).toHaveBeenCalledWith('/tracking/delete', { id: 1 }))
    unmount()
  })

  // A double click on Prolong, or a held Alt+P, must not send the row twice with
  // the same version: the second would be refused as changed (#1118).
  it('ignores a second prolong of the row while its first one runs', async () => {
    mockApiWith([{ entry: { ...DEFAULT_ENTRY, version: 4 } }])
    let finishProlong: () => void = () => undefined
    postJson.mockImplementationOnce(() => new Promise((resolve) => {
      finishProlong = () => {
        mockApiWith([{ entry: { ...DEFAULT_ENTRY, end: '12:00', version: 5 } }])
        resolve({ result: { ...DEFAULT_ENTRY, date: '2026-06-16', end: '12:00', version: 5 } })
      }
    }))
    const { getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Prolong' }))
    fireEvent.keyDown(document, { key: 'p', altKey: true })
    fireEvent.click(getByRole('button', { name: 'Prolong' }))
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(1))
    finishProlong()
    await new Promise((resolve) => setTimeout(resolve, 50))

    expect(postJson).toHaveBeenCalledTimes(1)
    expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ id: 1, version: 4 }))
    unmount()
  })

  it('refetches the list when a prolong is refused as changed elsewhere', async () => {
    const { getByRole, container, unmount, listFetches, before } = await renderRefusedAsChangedElsewhere()

    fireEvent.click(getByRole('button', { name: 'Prolong' }))

    await waitFor(() => expect(container.textContent).toContain('Changed elsewhere.'))
    expect(listFetches()).toBeGreaterThan(before)
    unmount()
  })

  it('scales the duration bars against the longest entry, with an hour as the floor', async () => {
    // A fixed scale drew 01:30, 02:00 and 03:15 as the same full bar. The longest
    // entry is the yardstick; below an hour the hour is, so short days keep the
    // same picture from one to the next.
    localStorage.setItem('tt-worklog-view', 'grouped')
    mockApiWith([
      { entry: { ...DEFAULT_ENTRY, id: 1, start: '09:00', end: '09:30', duration: '0:30', durationMinutes: 30 } },
      { entry: { ...DEFAULT_ENTRY, id: 2, start: '10:00', end: '10:15', duration: '0:15', durationMinutes: 15 } },
    ])
    const short = renderTracking()
    await waitFor(() => expect(short.container.querySelector('.duration-bar')).not.toBeNull())

    const widths = (root: HTMLElement): string[] =>
      [...root.querySelectorAll<HTMLElement>('.duration-bar')].map((bar) => bar.style.getPropertyValue('--duration-width'))

    // Nothing runs past an hour, so the hour is the scale: 30 min = half the track
    // (rows read latest-first, so the 15-minute entry comes first).
    expect(widths(short.container)).toEqual(['38px', '75px'])
    short.unmount()

    mockApiWith([
      { entry: { ...DEFAULT_ENTRY, id: 1, start: '09:00', end: '12:00', duration: '3:00', durationMinutes: 180 } },
      { entry: { ...DEFAULT_ENTRY, id: 2, start: '13:00', end: '14:30', duration: '1:30', durationMinutes: 90 } },
    ])
    const long = renderTracking()
    await waitFor(() => expect(long.container.querySelector('.duration-bar')).not.toBeNull())

    // The three-hour entry fills the track and the 90-minute one is half of it —
    // under the old fixed scale both filled it.
    expect(widths(long.container)).toEqual(['75px', '150px'])

    long.unmount()
  })

  it('opens the date editor from the block cell when the rows are ordered by customer', async () => {
    // A customer card names its customer and project, so its block column shows the
    // day instead — which was printed as a caption and could not be edited at all.
    localStorage.setItem('tt-worklog-view', 'grouped')
    localStorage.setItem('tt-worklog-sort', 'context')
    mockApi()
    const { container, getByLabelText, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('tbody.worklog-day')).not.toBeNull())

    const datePart = container.querySelector<HTMLElement>('td[data-col-key="context"] .worklog-part')
    expect(datePart?.textContent).toBe('2026-06-16')
    fireEvent.dblClick(datePart!)

    expect((getByLabelText('Date') as HTMLInputElement).value).toBe('2026-06-16')

    unmount()
  })

  it('Tab walks the fields INSIDE a composite cell before leaving it', async () => {
    // The grouped layout puts start and end in one cell. Tab used to walk cells, so
    // it stepped straight over the end of the entry — and off the row.
    localStorage.setItem('tt-worklog-view', 'grouped')
    mockApi()
    const { container, getByLabelText, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('tbody.worklog-day')).not.toBeNull())

    const startPart = container.querySelector<HTMLElement>('td[data-col-key="time"] .worklog-part')
    fireEvent.dblClick(startPart!)
    const startEditor = getByLabelText('Start')
    expect(startEditor).toBeInTheDocument()

    fireEvent.keyDown(startEditor, { key: 'Tab' })

    await waitFor(() => expect(getByLabelText('End')).toBeInTheDocument())

    unmount()
  })

  it('names an empty part instead of rendering nothing to click', async () => {
    // A part with no value was a zero-width span: on a new row there was no target
    // at all for the mouse.
    localStorage.setItem('tt-worklog-view', 'grouped')
    mockApiWith([{ entry: { ...DEFAULT_ENTRY, activity: 0 } }])
    const { container, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('tbody.worklog-day')).not.toBeNull())

    const empty = container.querySelector<HTMLElement>('td[data-col-key="context"] .worklog-part.is-empty')
    expect(empty?.textContent).toBe('Activity')

    unmount()
  })

  it('the editor of a part names its own field while it is empty', async () => {
    // No column heading stands over a part, so a new row opened on an empty box
    // with a caret and nothing saying a ticket number belongs in it.
    localStorage.setItem('tt-worklog-view', 'grouped')
    mockApi()
    const { container, getByTitle, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('tbody.worklog-day')).not.toBeNull())

    fireEvent.click(getByTitle(/Add entry/i))
    await waitFor(() => expect(container.querySelector('tr.tracking-row.is-new')).not.toBeNull())

    const editor = container.querySelector<HTMLInputElement>('tr.tracking-row.is-new input.inline-editor')
    expect(editor?.placeholder).toBe('Ticket')

    unmount()
  })

  it('a double-click inside an open editor stays in that field', async () => {
    // Double-clicking to select a word bubbles to the cell, which reopened it on
    // its primary field: editing the END time then committed the end value into
    // the START, and the row failed validation.
    localStorage.setItem('tt-worklog-view', 'grouped')
    mockApi()
    const { container, getByLabelText, queryByLabelText, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('tbody.worklog-day')).not.toBeNull())

    const parts = container.querySelectorAll<HTMLElement>('td[data-col-key="time"] .worklog-part')
    fireEvent.dblClick(parts[1]!)
    const endEditor = getByLabelText('End') as HTMLInputElement
    expect(endEditor.value).toBe('10:30')

    fireEvent.dblClick(endEditor)

    expect(queryByLabelText('Start')).toBeNull()
    expect((getByLabelText('End') as HTMLInputElement).value).toBe('10:30')

    unmount()
  })

  it('orders the customer cards by their names, not by their IDs', async () => {
    localStorage.setItem('tt-worklog-view', 'grouped')
    localStorage.setItem('tt-worklog-sort', 'context')
    mockTracking({
      entries: [
        { entry: { ...DEFAULT_ENTRY, id: 1, customer: 1, project: 4 } },
        { entry: { ...DEFAULT_ENTRY, id: 2, customer: 9, project: 5 } },
        { entry: { ...DEFAULT_ENTRY, id: 3, customer: 1, project: 4 } },
        { entry: { ...DEFAULT_ENTRY, id: 4, customer: 1, project: 6 } },
      ],
      customers: [{ customer: { id: 1, name: 'Zeta' } }, { customer: { id: 9, name: 'Alpha' } }],
      projects: [{ project: { id: 4, name: 'Shop', customer: 1 } }, { project: { id: 5, name: 'Site', customer: 9 } }, { project: { id: 6, name: 'App', customer: 1 } }],
    })
    const { container, unmount } = renderTracking()

    await waitFor(() => expect([...container.querySelectorAll('.worklog-day-date')].map((heading) => heading.textContent)).toEqual(['Alpha · Site', 'Zeta · App', 'Zeta · Shop']))
    expect([...container.querySelectorAll('tbody.worklog-day')].map((card) => card.querySelectorAll('tr.tracking-row').length)).toEqual([1, 1, 2])

    unmount()
  })

  it('a new row offers customer and project even when the cards are customers', async () => {
    // Ordered by customer, the block column shows the day and the activity — the
    // card names the rest. A row that has never been saved belongs to no card, so
    // that cell is the only place its customer and project can be entered, and
    // without them the entry could not be completed in this order at all.
    localStorage.setItem('tt-worklog-view', 'grouped')
    localStorage.setItem('tt-worklog-sort', 'context')
    mockApi()
    const { container, getByTitle, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('tbody.worklog-day')).not.toBeNull())

    fireEvent.click(getByTitle(/Add entry/i))
    await waitFor(() => expect(container.querySelector('tr.tracking-row.is-new')).not.toBeNull())

    const parts = [...container.querySelectorAll('tr.tracking-row.is-new td[data-col-key="context"] .worklog-part')]
      .map((part) => part.textContent)
    expect(parts).toEqual(['2024-01-15', 'Customer', 'Project', 'Activity'])

    unmount()
  })

  it('an empty editor keeps the box its placeholder needs', async () => {
    // The editor fills its ghost. An empty ghost is zero pixels high, so the
    // ticket editor of a new row was there but invisible — the row showed no
    // ticket field at all.
    localStorage.setItem('tt-worklog-view', 'grouped')
    mockApi()
    const { container, getByTitle, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('tbody.worklog-day')).not.toBeNull())

    fireEvent.click(getByTitle(/Add entry/i))
    await waitFor(() => expect(container.querySelector('tr.tracking-row.is-new')).not.toBeNull())

    const ghost = container.querySelector('tr.tracking-row.is-new .worklog-part-edit .inline-ghost')
    expect(ghost?.textContent).toBe('Ticket')

    unmount()
  })

  it('renders customer cards when the rows are already in the query cache', async () => {
    // createMemo evaluates its body at once. With the entries cached — which is
    // what coming back to the page looks like — the grouping memo ran during setup
    // and called relationLabel while that const was still in its temporal dead
    // zone. The ReferenceError came out of the route's render, so the page stayed
    // blank and the whole app stopped reacting to clicks until a reload.
    localStorage.setItem('tt-worklog-view', 'grouped')
    localStorage.setItem('tt-worklog-sort', 'context')
    mockApi()
    const queryClient = createTestQueryClient()
    queryClient.setQueryData(['tracking-entries', 3], [{ entry: DEFAULT_ENTRY }])

    const { container, unmount } = renderWithProviders(() => <Tracking />, { queryClient })

    await waitFor(() => expect(container.querySelector('tbody.worklog-day')).not.toBeNull())
    expect(container.querySelectorAll('tr.tracking-row').length).toBeGreaterThan(0)

    unmount()
  })

  it('opens the field the block cell shows after the order changes in the grouped view', async () => {
    // A double-click on the block cell edits its primary field, and that field
    // depends on the order: the project by time, the date by customer. The cell
    // must follow an order change made while the grid is on screen.
    localStorage.setItem('tt-worklog-view', 'grouped')
    mockApi()
    const { container, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('tbody.worklog-day')).not.toBeNull())

    const groups = container.querySelectorAll('[role="radiogroup"]')
    fireEvent.keyDown(groups[groups.length - 1]!, { key: 'ArrowRight' })
    await waitFor(() => expect(container.querySelector('td[data-col-key="context"]')?.textContent).not.toContain('ACME'))

    const cell = container.querySelector<HTMLElement>('td[data-col-key="context"]')!
    fireEvent.dblClick(cell)

    await waitFor(() => expect(cell.querySelector('input.inline-date-input')).not.toBeNull())
    expect(document.querySelector('.combobox-input')).toBeNull()

    unmount()
  })

  it('changes the order with the arrow keys', async () => {
    // The order switch is a radiogroup: only the checked option is a tab stop, so
    // without arrow keys the other order could be reached by pointer only.
    localStorage.setItem('tt-worklog-view', 'grouped')
    mockApi()
    const { container, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('tbody.worklog-day')).not.toBeNull())

    const groups = container.querySelectorAll('[role="radiogroup"]')
    const order = groups[groups.length - 1]!
    const checked = (): string | null =>
      order.querySelector('[aria-checked="true"]')?.getAttribute('data-segment-value') ?? null
    expect(checked()).toBe('time')

    fireEvent.keyDown(order, { key: 'ArrowRight' })

    expect(checked()).toBe('context')

    unmount()
  })

  // One body, two orders: the block key is the CONTEXT ordered by time and the DAY
  // ordered by customer, so both comparisons need pinning — but they differ only in
  // the fixture, and two copies of the same case is duplication the quality gate
  // rightly objects to. Three rows each: the first two share a block, the third
  // opens another.
  it.each([
    ['time', [
      { entry: { ...DEFAULT_ENTRY, id: 1, activity: 5 } },
      { entry: { ...DEFAULT_ENTRY, id: 2, activity: 5, start: '11:00', end: '12:00' } },
      { entry: { ...DEFAULT_ENTRY, id: 3, activity: 9, start: '08:00', end: '09:00' } },
    ]],
    ['context', [
      { entry: { ...DEFAULT_ENTRY, id: 1, date: '16/06/2026' } },
      { entry: { ...DEFAULT_ENTRY, id: 2, date: '16/06/2026', start: '11:00', end: '12:00' } },
      { entry: { ...DEFAULT_ENTRY, id: 3, date: '15/06/2026', start: '08:00', end: '09:00' } },
    ]],
  ])('closes every block with the accent line (%s order)', async (sort, entries) => {
    // The line belongs to the END of a block — including the last block of a card,
    // which was left without one while it was drawn at the top of the next block.
    localStorage.setItem('tt-worklog-view', 'grouped')
    localStorage.setItem('tt-worklog-sort', sort as string)
    mockApiWith(entries as unknown[])
    const { container, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('tbody.worklog-day')).not.toBeNull())

    const closes = [...container.querySelectorAll('tr.tracking-row')].map((row) => row.classList.contains('is-block-end'))
    // Row 2 closes the first block; row 3 is the last of the card and closes the second.
    expect(closes).toEqual([false, true, true])

    unmount()
  })

  it('the grouped view drops the date column — the day heading carries it (Befund 8)', async () => {
    localStorage.setItem('tt-worklog-view', 'grouped')
    mockApi()
    const { container, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('tbody.worklog-day')).not.toBeNull())

    expect(container.querySelector('th[data-col-key="date"]')).toBeNull()
    expect(container.querySelector('.worklog-day-date')).not.toBeNull()

    unmount()
  })

  it('completes a partial day typed in the date cell to an ISO date on Enter (#572)', async () => {
    vi.setSystemTime(new Date('2026-07-08T12:00:00'))
    mockApi()
    postJson.mockResolvedValue({})
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    const editor = editCell(container, 'date')
    fireEvent.input(editor, { target: { value: '7' } })
    fireEvent.keyDown(editor, { key: 'Enter' }) // commit → type-the-day completion → auto-save

    await waitFor(() =>
      expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ id: 1, date: '2026-07-07' })),
    )

    unmount()
  })

  it('seeds the date editor with a typed digit and completes it on Enter (seedChar + autocomplete)', async () => {
    vi.setSystemTime(new Date('2026-07-08T12:00:00'))
    mockApi()
    postJson.mockResolvedValue({})
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    const dateCell = container.querySelector<HTMLElement>('td[data-col-key="date"]')!
    dateCell.focus()
    fireEvent.keyDown(dateCell, { key: '5' }) // printable key opens the editor seeded with '5'
    const editor = dateCell.querySelector<HTMLInputElement>('input.inline-date-input')!
    expect(editor.value).toBe('5')
    fireEvent.keyDown(editor, { key: 'Enter' })

    await waitFor(() =>
      expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ date: '2026-07-05' })),
    )

    unmount()
  })

  it('shows a grey ghost preview of the completed date while typing in the date cell (#572)', async () => {
    vi.setSystemTime(new Date('2026-07-08T12:00:00'))
    mockApi()
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    const editor = editCell(container, 'date')
    fireEvent.input(editor, { target: { value: '7' } })
    const dateCell = container.querySelector<HTMLElement>('td[data-col-key="date"]')!
    await waitFor(() => expect(dateCell.querySelector('.inline-date-ghost')?.textContent).toBe('2026-07-07'))
    // The typed value is never disturbed by the ghost.
    expect(editor.value).toBe('7')

    unmount()
  })

  it('opens the calendar from the date cell; picking a day commits its ISO without a premature save (#572)', async () => {
    // DEFAULT_ENTRY's date (2026-06-16) pins the calendar to June 2026.
    mockApi()
    postJson.mockResolvedValue({})
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    const dateCell = container.querySelector<HTMLElement>('td[data-col-key="date"]')!
    dateCell.focus()
    fireEvent.keyDown(dateCell, { key: 'Enter' })
    const trigger = dateCell.querySelector<HTMLButtonElement>('.inline-date-trigger')!
    expect(trigger).not.toBeNull()
    fireEvent.click(trigger)

    const day = await waitFor(() => {
      const el = document.querySelector('button[data-iso="2026-06-20"]')
      expect(el).not.toBeNull()

      return el as HTMLButtonElement
    })
    // Opening the calendar neither saved nor tore down the editor.
    expect(postJson).not.toHaveBeenCalled()
    expect(dateCell.querySelector('input.inline-date-input')).not.toBeNull()

    fireEvent.click(day)
    await waitFor(() =>
      expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ id: 1, date: '2026-06-20' })),
    )
    // Picking a day commits exactly once — no double-commit from the calendar's
    // onSelect finish() plus a stray blur/keyboard path.
    expect(postJson).toHaveBeenCalledTimes(1)

    unmount()
  })

  it('hides the date ghost once a full ISO date is typed in the grid (#572)', async () => {
    vi.setSystemTime(new Date('2026-07-08T12:00:00'))
    mockApi()
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    const editor = editCell(container, 'date')
    fireEvent.input(editor, { target: { value: '2026-07-07' } })
    const dateCell = container.querySelector<HTMLElement>('td[data-col-key="date"]')!
    // A complete ISO date matches its own display, so no redundant ghost echo.
    await waitFor(() => expect(dateCell.querySelector('.inline-date-ghost')).toBeNull())

    unmount()
  })

  it('parses a terse start time to H:i before saving', async () => {
    mockApi()
    postJson.mockResolvedValue({})
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    const editor = editCell(container, 'start')
    fireEvent.input(editor, { target: { value: '8' } })
    fireEvent.keyDown(editor, { key: 'Enter' })
    ;(getByRole('combobox') as HTMLElement).focus()

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ start: '08:00' })))

    unmount()
  })

  it('blocks a save with start >= end and shows a localized message, no round-trip (#441)', async () => {
    mockApi()
    postJson.mockResolvedValue({})
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    // DEFAULT_ENTRY is 09:00–10:30; set end == start (09:00) and commit.
    const editor = editCell(container, 'end')
    fireEvent.input(editor, { target: { value: '09:00' } })
    fireEvent.keyDown(editor, { key: 'Enter' })

    // Localized validation message shown — and crucially no /tracking/save round-
    // trip (the old behaviour surfaced the backend's untranslated 422 instead).
    await waitFor(() => expect(screen.getByText('Start time must be before end time.')).toBeInTheDocument())
    expect(postJson).not.toHaveBeenCalledWith('/tracking/save', expect.anything())

    unmount()
  })

  it('refreshes the header day/week/month totals after a save (#446)', async () => {
    mockApi()
    // A complete save response so the post-save upsert succeeds and the flow
    // reaches the header refresh (an empty {} would throw in savedEntryToRow).
    postJson.mockResolvedValue({
      result: {
        id: 1, date: '2026-06-16', start: '09:00', end: '10:30', user: 1,
        customer: 1, project: 4, activity: 5, duration: '1:30', durationMinutes: 90, class: 0, ticket: 'XYZ-9',
      },
    })
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    const editor = editCell(container, 'ticket')
    fireEvent.input(editor, { target: { value: 'xyz-9' } })
    fireEvent.keyDown(editor, { key: 'Enter' })

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.anything()))
    // The save also re-pulls the server header's totals (otherwise stale until F5).
    await waitFor(() => expect(getJson).toHaveBeenCalledWith('/api/v2/time-balance'))

    unmount()
  })

  it('keeps a Jira authorization notice with the connect link after a save Jira refused (#911)', async () => {
    mockApi()
    postJson.mockResolvedValue({
      result: {
        id: 1, date: '2026-06-16', start: '09:00', end: '10:30', user: 1,
        customer: 1, project: 4, activity: 5, duration: '1:30', durationMinutes: 90, class: 0, ticket: 'XYZ-9',
      },
      jiraAuthorization: [{ ticketSystemId: 3, ticketSystemName: 'Acme Jira', url: '/jira/connect/3' }],
    })
    const { getByRole, findByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    const editor = editCell(container, 'ticket')
    fireEvent.input(editor, { target: { value: 'xyz-9' } })
    fireEvent.keyDown(editor, { key: 'Enter' })

    const link = await findByRole('link', { name: 'Authorize TimeTracker in Acme Jira' })
    expect(link.getAttribute('href')).toBe('/jira/connect/3')

    // One message through the page's single polite live region, which stays
    // mounted: a region inserted already filled is often not read, and a second
    // region competing with "Entry saved" may be dropped.
    const liveRegions = container.querySelectorAll('[role="status"], [aria-live]')
    expect(liveRegions).toHaveLength(1)
    await waitFor(() => expect(liveRegions[0]?.textContent).toContain('did not reach Acme Jira'))

    // Dismissing hands focus to the grid, not to <body>.
    const dismiss = getByRole('button', { name: 'Dismiss' })
    dismiss.focus() // a real click focuses the button; fireEvent.click does not
    expect(document.activeElement).toBe(dismiss)
    fireEvent.click(dismiss)
    expect(document.activeElement).not.toBe(document.body)
    expect(document.activeElement?.closest('[role="grid"]')).not.toBeNull()

    unmount()
  })

  it('announces the refusal after a prolong Jira refused (#911)', async () => {
    mockApi()
    postJson.mockResolvedValue({
      result: { ...DEFAULT_ENTRY, date: '2026-06-16', end: '12:00' },
      jiraAuthorization: [{ ticketSystemId: 3, ticketSystemName: 'Acme Jira', url: '/jira/connect/3' }],
    })
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Prolong' }))

    const liveRegion = container.querySelector('[role="status"]')
    await waitFor(() => expect(liveRegion?.textContent).toBe(
      'End time set to now. Entry saved, but its worklog did not reach Acme Jira: TimeTracker is not authorized in Jira for your account.',
    ))

    unmount()
  })

  it('keeps a notice while the worklog of a saved entry is not booked, and drops it once it is (#1251)', async () => {
    mockApi()
    const missingText = 'Entry saved, but no worklog was booked: Acme Jira has no ticket XYZ-9, or your account may not see it. Check the ticket number.'
    const failedText = 'Entry saved, but the worklog for ticket XYZ-8 in Acme Jira is not confirmed: the request failed, or the worklog was changed or removed there. Check the worklog there.'
    const reasons: Record<string, string> = { 'XYZ-9': 'ticket_not_found', 'XYZ-8': 'failed' }
    postJson.mockImplementation((_path: string, payload: Record<string, unknown>) => {
      const ticket = String(payload.ticket).toUpperCase()

      return Promise.resolve({
        result: { ...DEFAULT_ENTRY, date: '2026-06-16', ticket },
        ...(reasons[ticket] === undefined ? {} : { worklogNotBooked: [{ entryId: 1, reason: reasons[ticket], ticket, ticketSystemId: 3, ticketSystemName: 'Acme Jira' }] }),
      })
    })
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())
    const noticeTexts = (): string[] => [...container.querySelectorAll('.worklog-not-booked-notice p')].map((p) => p.textContent ?? '')
    const saveTicket = async (ticket: string, calls: number): Promise<void> => {
      const editor = editCell(container, 'ticket')
      fireEvent.input(editor, { target: { value: ticket } })
      fireEvent.keyDown(editor, { key: 'Enter' })
      await waitFor(() => expect(saveCalls()).toHaveLength(calls))
    }

    await saveTicket('xyz-9', 1)
    await waitFor(() => expect(noticeTexts()).toEqual([missingText]))
    // The page has one live region, and it says the same in place of "Entry saved".
    const liveRegions = container.querySelectorAll('[role="status"], [aria-live]')
    expect(liveRegions).toHaveLength(1)
    await waitFor(() => expect(liveRegions[0]?.textContent).toBe(missingText))

    // The next save fails in another way: nothing is booked, so a notice stays.
    await saveTicket('xyz-8', 2)
    await waitFor(() => expect(noticeTexts()).toEqual([failedText]))
    await waitFor(() => expect(liveRegions[0]?.textContent).toBe(failedText))

    await saveTicket('xyz-7', 3)
    await waitFor(() => expect(noticeTexts()).toEqual([]))
    await waitFor(() => expect(liveRegions[0]?.textContent).toBe('Entry saved'))

    unmount()
  })

  it('tells after a prolong that no worklog was booked, until dismissed or the entry is deleted (#1251)', async () => {
    mockApi()
    postJson.mockResolvedValue({
      result: { ...DEFAULT_ENTRY, date: '2026-06-16', end: '12:00' },
      worklogNotBooked: [{ entryId: 1, reason: 'ticket_not_found', ticket: 'ABC-1', ticketSystemId: 3, ticketSystemName: 'Acme Jira' }],
    })
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())
    const notice = (): Element | null => container.querySelector('.worklog-not-booked-notice')

    fireEvent.click(getByRole('button', { name: 'Prolong' }))
    await waitFor(() => expect(notice()).not.toBeNull())
    await waitFor(() => expect(container.querySelector('[role="status"]')?.textContent).toBe(
      'End time set to now. Entry saved, but no worklog was booked: Acme Jira has no ticket ABC-1, or your account may not see it. Check the ticket number.',
    ))

    const dismiss = getByRole('button', { name: 'Dismiss' })
    dismiss.focus() // a real click focuses the button; fireEvent.click does not
    fireEvent.click(dismiss)
    expect(notice()).toBeNull()
    expect(document.activeElement?.closest('[role="grid"]')).not.toBeNull()

    fireEvent.click(getByRole('button', { name: 'Prolong' }))
    await waitFor(() => expect(notice()).not.toBeNull())
    postForm.mockResolvedValue('{"success":true}')
    fireEvent.click(getByRole('button', { name: 'Delete' }))
    fireEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Delete' }))
    await waitFor(() => expect(notice()).toBeNull())

    unmount()
  })

  it('announces each row its own Jira result when two rows save at once (#911)', async () => {
    const second = { ...DEFAULT_ENTRY, id: 2, start: '11:00', end: '12:00', ticket: 'DEF-2', description: 'Other' }
    mockApiWith([{ entry: DEFAULT_ENTRY }, { entry: second }])
    // Row 1's save is refused by Jira, row 2's is not.
    postJson.mockImplementation((path: string, payload: Record<string, unknown>) => Promise.resolve(payload.id === 1
      ? { result: { ...DEFAULT_ENTRY, date: '2026-06-16', ticket: 'XYZ-9' }, jiraAuthorization: [{ ticketSystemId: 3, ticketSystemName: 'Acme Jira', url: '/jira/connect/3' }] }
      : { result: { ...second, date: '2026-06-16', ticket: 'XYZ-8' } }))
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'DEF-2' })).toBeInTheDocument())

    // Hold every worklog refetch from here on, so row 1's save is still waiting
    // for its refetch when row 2 saves.
    let releaseRefetch: () => void = () => {}
    const refetchGate = new Promise<void>((resolve) => { releaseRefetch = resolve })
    const plainGetJson = getJson.getMockImplementation()
    getJson.mockImplementation(async (path: string) => {
      if (path.startsWith('/getData/days/')) {
        await refetchGate
      }

      return plainGetJson?.(path)
    })

    // Every text the live region has shown: a MutationObserver runs once per batch,
    // so collect the replaced values from the records and add the current text.
    const liveRegion = container.querySelector('[role="status"]')!
    const replaced: string[] = []
    const collect = (records: MutationRecord[]): void => {
      for (const record of records) {
        if (record.type === 'characterData') {
          replaced.push(record.oldValue ?? '')
        }
        for (const node of record.removedNodes) {
          replaced.push(node.textContent ?? '')
        }
      }
    }
    const observer = new MutationObserver(collect)
    observer.observe(liveRegion, { childList: true, characterData: true, characterDataOldValue: true, subtree: true })
    const announced = (): string[] => [...replaced, liveRegion.textContent ?? ''].filter((text) => text !== '')

    const first = container.querySelector<HTMLElement>('td[data-row-id="1"][data-col-key="ticket"]')!
    first.focus()
    fireEvent.keyDown(first, { key: 'Enter' })
    const firstEditor = first.querySelector('input')!
    fireEvent.input(firstEditor, { target: { value: 'xyz-9' } })
    fireEvent.keyDown(firstEditor, { key: 'Enter' })
    await waitFor(() => expect(saveCalls()).toHaveLength(1))

    const secondCell = container.querySelector<HTMLElement>('td[data-row-id="2"][data-col-key="ticket"]')!
    secondCell.focus()
    fireEvent.keyDown(secondCell, { key: 'Enter' })
    const secondEditor = secondCell.querySelector('input')!
    fireEvent.input(secondEditor, { target: { value: 'xyz-8' } })
    fireEvent.keyDown(secondEditor, { key: 'Enter' })
    await waitFor(() => expect(saveCalls()).toHaveLength(2))

    releaseRefetch()
    await waitFor(() => {
      collect(observer.takeRecords())
      expect(announced()).toHaveLength(2)
    })
    observer.disconnect()

    expect(announced().sort()).toEqual([
      'Entry saved',
      'Entry saved, but its worklog did not reach Acme Jira: TimeTracker is not authorized in Jira for your account.',
    ])

    unmount()
  })

  it('deletes an entry via /tracking/delete after confirmation', async () => {
    mockApi()
    postJson.mockResolvedValue({ success: true })
    const { getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    // The trash icon opens an in-page confirmation dialog (no native window.confirm);
    // confirming there triggers the actual delete.
    fireEvent.click(getByRole('button', { name: 'Delete' }))
    const dialog = await screen.findByRole('dialog')
    fireEvent.click(within(dialog).getByRole('button', { name: 'Delete' }))

    // /tracking/delete is form-encoded (reads $request->request), so it goes
    // out via postForm — not postJson.
    await waitFor(() => expect(postForm).toHaveBeenCalledWith('/tracking/delete', { id: 1 }))

    unmount()
  })

  it('warns that deleting one half of a human/agent pair deletes both (ADR-025)', async () => {
    mockTracking({
      entries: [{ entry: { ...DEFAULT_ENTRY, class: 0, pairedEntry: 2 } }],
      customers: [{ customer: { id: 1, name: 'ACME' } }],
      projects: [{ project: { id: 4, name: 'Site' } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    const { getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('button', { name: 'Delete' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Delete' }))
    const dialog = await screen.findByRole('dialog')

    expect(dialog.textContent).toContain('This permanently deletes both entries.')
    expect(dialog.textContent).not.toContain('This permanently deletes the selected worklog entry.')

    unmount()
  })

  it('maps a ticket prefix to its project and customer on commit', async () => {
    mockTracking({
      entries: [{ entry: { ...DEFAULT_ENTRY, customer: 0, project: 0, ticket: '', class: 0 } }],
      customers: [{ customer: { id: 7, name: 'ACME' } }],
      projects: [{ project: { id: 9, name: 'Apollo', customer: 7, jiraId: 'APO' } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    postJson.mockResolvedValue({})
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Work' })).toBeInTheDocument())

    const editor = editCell(container, 'ticket')
    fireEvent.input(editor, { target: { value: 'apo-42' } })
    fireEvent.keyDown(editor, { key: 'Enter' })
    ;(getByRole('combobox') as HTMLElement).focus()

    await waitFor(() =>
      expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ ticket: 'APO-42', project: 9, customer: 7 })),
    )

    unmount()
  })

  // #1084: an entry without customer and project, and the project Apollo of customer ACME.
  function mockApolloPick(): void {
    mockTracking({
      entries: [{ entry: { ...DEFAULT_ENTRY, customer: 0, project: 0, class: 0 } }],
      customers: [{ customer: { id: 7, name: 'ACME' } }],
      projects: [{ project: { id: 9, name: 'Apollo', customer: 7 } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    postJson.mockResolvedValue({})
  }

  // #1084: an entry on project Site of customer ACME, with Globex as a second customer.
  const siteEntryOfAcme = {
    entries: [{ entry: { ...DEFAULT_ENTRY, customer: 1, project: 4, class: 0 } }],
    customers: [{ customer: { id: 1, name: 'ACME' } }, { customer: { id: 2, name: 'Globex' } }],
  }

  it('picking a project sets its customer (#1084)', async () => {
    mockApolloPick()
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Work' })).toBeInTheDocument())

    editCell(container, 'project')
    fireEvent.click(await screen.findByRole('option', { name: 'Apollo' }))

    await waitFor(() => expect(container.querySelector('td[data-col-key="customer"]')?.textContent).toBe('ACME'))
    await waitFor(() =>
      expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ project: 9, customer: 7 })),
    )

    unmount()
  })

  it('picking a global project keeps the entry\'s customer (#1084)', async () => {
    mockTracking({
      ...siteEntryOfAcme,
      projects: [{ project: { id: 4, name: 'Site', customer: 1 } }, { project: { id: 9, name: 'Internal', customer: 2, global: true } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    postJson.mockResolvedValue({})
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Site' })).toBeInTheDocument())

    editCell(container, 'project')
    fireEvent.click(await screen.findByRole('option', { name: 'Internal' }))

    await waitFor(() =>
      expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ project: 9, customer: 1 })),
    )
    expect(container.querySelector('td[data-col-key="customer"]')?.textContent).toBe('ACME')

    unmount()
  })

  it('a ticket that maps to a global project keeps the entry\'s customer (#1084)', async () => {
    mockTracking({
      ...siteEntryOfAcme,
      projects: [{ project: { id: 4, name: 'Site', customer: 1 } }, { project: { id: 9, name: 'Internal', customer: 2, global: true, jiraId: 'INT' } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    postJson.mockResolvedValue({})
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Site' })).toBeInTheDocument())

    const editor = editCell(container, 'ticket')
    fireEvent.input(editor, { target: { value: 'int-7' } })
    fireEvent.keyDown(editor, { key: 'Enter' })
    ;(getByRole('combobox') as HTMLElement).focus()

    await waitFor(() =>
      expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ ticket: 'INT-7', project: 9, customer: 1 })),
    )
    expect(container.querySelector('td[data-col-key="customer"]')?.textContent).toBe('ACME')

    unmount()
  })

  it('changing the customer clears a project of another customer (#1084)', async () => {
    mockTracking({
      ...siteEntryOfAcme,
      projects: [{ project: { id: 4, name: 'Site', customer: 1 } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Site' })).toBeInTheDocument())

    editCell(container, 'customer')
    fireEvent.click(await screen.findByRole('option', { name: 'Globex' }))

    await waitFor(() => expect(container.querySelector('td[data-col-key="customer"]')?.textContent).toBe('Globex'))
    expect(container.querySelector('td[data-col-key="project"]')?.textContent).toBe('')

    unmount()
  })

  it('picking a project in the grouped view sets its customer (#1084)', async () => {
    localStorage.setItem('tt-worklog-view', 'grouped')
    mockApolloPick()
    const { container, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('tbody.worklog-day')).not.toBeNull())

    const parts = (): HTMLElement[] => [...container.querySelectorAll<HTMLElement>('td[data-col-key="context"] .worklog-part')]
    const projectPart = parts().find((part) => part.textContent === 'Project')
    fireEvent.dblClick(projectPart!)
    fireEvent.click(await screen.findByRole('option', { name: 'Apollo' }))

    await waitFor(() => expect(parts().map((part) => part.textContent)).toContain('ACME'))
    await waitFor(() =>
      expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ project: 9, customer: 7 })),
    )

    unmount()
  })

  it('derives the project from a ticket whose prefix is one of several in jiraId (#453)', async () => {
    // jiraId is a comma-separated prefix list; an external ticket like ACMESUP-…
    // must still resolve the project (an exact jiraId === prefix match missed it,
    // so the wrong/no project was sent and the save was rejected as invalid).
    mockTracking({
      entries: [{ entry: { ...DEFAULT_ENTRY, customer: 0, project: 0, ticket: '', class: 0 } }],
      customers: [{ customer: { id: 7, name: 'Acme' } }],
      projects: [{ project: { id: 9, name: 'Acme Support', customer: 7, jiraId: 'SA, ACMESUP' } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    postJson.mockResolvedValue({})
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Work' })).toBeInTheDocument())

    const editor = editCell(container, 'ticket')
    fireEvent.input(editor, { target: { value: 'acmesup-1067002' } })
    fireEvent.keyDown(editor, { key: 'Enter' })
    ;(getByRole('combobox') as HTMLElement).focus()

    await waitFor(() =>
      expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ ticket: 'ACMESUP-1067002', project: 9, customer: 7 })),
    )

    unmount()
  })

  it('resolves a ticket by an exact subticket over a foreign prefix match', async () => {
    // Project 9 owns the 'FOREIGN' prefix, but the same key is an exact subticket
    // of project 10 — the subticket match wins (more specific, and the backend
    // accepts it the same way via isKnownSubticket).
    mockTracking({
      entries: [{ entry: { ...DEFAULT_ENTRY, customer: 0, project: 0, ticket: '', class: 0 } }],
      customers: [{ customer: { id: 7, name: 'A' } }, { customer: { id: 8, name: 'B' } }],
      projects: [
        { project: { id: 9, name: 'Prefix owner', customer: 7, jiraId: 'FOREIGN' } },
        { project: { id: 10, name: 'Subticket owner', customer: 8, jiraId: 'SUB', subtickets: 'FOREIGN-9, FOREIGN-10' } },
      ],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    postJson.mockResolvedValue({})
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Work' })).toBeInTheDocument())

    const editor = editCell(container, 'ticket')
    fireEvent.input(editor, { target: { value: 'foreign-9' } })
    fireEvent.keyDown(editor, { key: 'Enter' })
    ;(getByRole('combobox') as HTMLElement).focus()

    await waitFor(() =>
      expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ ticket: 'FOREIGN-9', project: 10, customer: 8 })),
    )

    unmount()
  })

  describe('the project list behind the ticket field (#1249)', () => {
    const customers = [{ customer: { id: 7, name: 'A' } }, { customer: { id: 8, name: 'B' } }]
    const prefixOwner = { project: { id: 9, name: 'Prefix owner', customer: 7, jiraId: 'FOREIGN' } }
    const ownerWith = (subtickets: string) => ({ project: { id: 10, name: 'Subticket owner', customer: 8, jiraId: 'SUB', subtickets } })
    // The list as the page loaded it, and as the server has it after a sync found FOREIGN-9.
    const before = [prefixOwner, ownerWith('FOREIGN-10')]
    const after = [prefixOwner, ownerWith('FOREIGN-9, FOREIGN-10')]
    const ENTRY = { ...DEFAULT_ENTRY, customer: 0, project: 0, ticket: '', class: 0 }
    const reads = (path: string): number => getJson.mock.calls.filter(([called]) => called === path).length

    // The first read of the project list answers `before`; every later one is settled by the test.
    function mockLaterList(entry: Record<string, unknown> = ENTRY): { answer: (rows: unknown[]) => void; fail: (error: Error) => void } {
      mockTracking({ entries: [{ entry }], customers, activities: [{ activity: { id: 5, name: 'Dev' } }] })
      const rest = getJson.getMockImplementation()!
      let answer!: (rows: unknown[]) => void
      let fail!: (error: Error) => void
      const later = new Promise<unknown[]>((resolve, reject) => { answer = resolve; fail = reject })
      getJson.mockImplementation((path: string) => {
        if (path !== '/getAllProjects') {
          return rest(path)
        }

        return reads('/getAllProjects') === 1 ? Promise.resolve(before) : later
      })
      postJson.mockResolvedValue({})

      return { answer, fail }
    }

    async function renderAfterAMinute(): Promise<ReturnType<typeof renderTracking>> {
      const page = renderTracking()
      await waitFor(() => expect(page.container.querySelector('td[data-col-key="description"]')).toHaveTextContent('Work'))
      vi.setSystemTime(Date.now() + 61_000)

      return page
    }

    it('reads the projects again when the ticket field opens, so a new subticket finds its project', async () => {
      const list = mockLaterList()
      const { getByRole, container, unmount } = await renderAfterAMinute()

      const editor = editCell(container, 'ticket')
      expect(reads('/getAllProjects')).toBe(2)
      expect(reads('/getCustomers')).toBe(2)
      list.answer(after)
      await new Promise((resolve) => { setTimeout(resolve) })
      fireEvent.input(editor, { target: { value: 'foreign-9' } })
      fireEvent.keyDown(editor, { key: 'Enter' })
      ;(getByRole('combobox') as HTMLElement).focus()

      await waitFor(() =>
        expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ ticket: 'FOREIGN-9', project: 10, customer: 8 })),
      )

      unmount()
    })

    it('does not read the projects again within a minute', async () => {
      mockLaterList()
      const { container, unmount } = await renderAfterAMinute()
      vi.setSystemTime(Date.now() - 2_000)

      editCell(container, 'ticket')
      expect(reads('/getAllProjects')).toBe(1)
      expect(reads('/getCustomers')).toBe(1)

      unmount()
    })

    it('does not read the projects again for another field', async () => {
      mockLaterList()
      const { container, unmount } = await renderAfterAMinute()

      editCell(container, 'description')
      expect(reads('/getAllProjects')).toBe(1)

      unmount()
    })

    it.each([['flat', 'time'], ['grouped', 'time'], ['grouped', 'context']])('keeps the typed ticket when the projects arrive during the edit (%s view, order by %s)', async (view, order) => {
      localStorage.setItem('tt-worklog-view', view)
      localStorage.setItem('tt-worklog-sort', order)
      const list = mockLaterList({ ...ENTRY, customer: 7, project: 9 })
      const { container, unmount } = await renderAfterAMinute()

      const part = container.querySelector<HTMLElement>(view === 'flat' ? 'td[data-col-key="ticket"]' : '.worklog-ticket')!
      const cell = part.closest('td')!
      fireEvent.dblClick(part)
      const editor = cell.querySelector<HTMLInputElement>('input')!
      editor.focus()
      fireEvent.input(editor, { target: { value: 'foreign-9' } })
      // The projects change their names too, so whatever shows one is rendered anew.
      list.answer([{ project: { ...prefixOwner.project, name: 'Renamed' } }, ownerWith('FOREIGN-9')])
      await waitFor(() => expect(container.textContent).toContain('Renamed'))

      const shown = container.querySelector<HTMLInputElement>('td input')!
      expect(shown.value.toUpperCase()).toBe('FOREIGN-9')
      expect(document.activeElement).toBe(shown)

      unmount()
    })

    // Tab after the ticket opens the next empty picker while the list is still on its way.
    it.each([
      ['flat', 'time', 'foreign-9', 'activity'], ['grouped', 'time', 'foreign-9', 'activity'], ['grouped', 'context', 'foreign-9', 'activity'],
      ['flat', 'time', 'other-1', 'customer'], ['grouped', 'time', 'other-1', 'customer'], ['grouped', 'context', 'other-1', 'activity'],
    ])('keeps the text typed in the next picker when the projects arrive (%s view, order by %s, %s, %s)', async (view, order, ticket, next) => {
      localStorage.setItem('tt-worklog-view', view)
      localStorage.setItem('tt-worklog-sort', order)
      const list = mockLaterList({ ...ENTRY, activity: 0 })
      const { container, unmount } = await renderAfterAMinute()

      fireEvent.dblClick(container.querySelector(view === 'flat' ? 'td[data-col-key="ticket"]' : '.worklog-ticket')!)
      const field = container.querySelector<HTMLInputElement>('td input')!
      fireEvent.input(field, { target: { value: ticket } })
      fireEvent.keyDown(field, { key: 'Tab' })
      await waitFor(() => expect(document.querySelector('.combobox-content .combobox-item')).not.toBeNull())
      const picker = document.querySelector<HTMLInputElement>('.combobox-input')!
      expect(picker.getAttribute('aria-label')?.toLowerCase()).toContain(next)
      fireEvent.input(picker, { target: { value: 'D' } })
      list.answer([...after, { project: { id: 11, name: 'New project', customer: 7, jiraId: 'NEW' } }])
      await new Promise((resolve) => { setTimeout(resolve, 50) })

      expect(document.querySelector('.combobox-input')).toBe(picker)
      expect(picker.value).toBe('D')

      unmount()
    })

    it.each([['flat', 'time'], ['grouped', 'time'], ['grouped', 'context']])('keeps the text typed in the next picker when the project of the row gets a new name (%s view, order by %s)', async (view, order) => {
      localStorage.setItem('tt-worklog-view', view)
      localStorage.setItem('tt-worklog-sort', order)
      const list = mockLaterList({ ...ENTRY, customer: 7, project: 9 })
      const { container, unmount } = await renderAfterAMinute()

      fireEvent.dblClick(container.querySelector(view === 'flat' ? 'td[data-col-key="ticket"]' : '.worklog-ticket')!)
      const field = container.querySelector<HTMLInputElement>('td input')!
      fireEvent.input(field, { target: { value: 'foreign-9' } })
      fireEvent.keyDown(field, { key: 'Tab' })
      await waitFor(() => expect(document.querySelector('.combobox-content .combobox-item')).not.toBeNull())
      const picker = document.querySelector<HTMLInputElement>('.combobox-input')!
      fireEvent.input(picker, { target: { value: 'D' } })
      list.answer([{ project: { ...prefixOwner.project, name: 'Renamed' } }, ownerWith('')])
      await waitFor(() => expect(container.textContent).toContain('Renamed'))

      expect(document.querySelector('.combobox-input')).toBe(picker)
      expect(picker.value).toBe('D')
      if (order === 'context') {
        expect(container.querySelector('.worklog-day-date')).toHaveTextContent('A · Renamed')
      }

      unmount()
    })

    it('keeps the known list when the read fails', async () => {
      const list = mockLaterList({ ...ENTRY, customer: 7, project: 9 })
      const { container, unmount } = await renderAfterAMinute()

      const editor = editCell(container, 'ticket')
      list.fail(new Error('offline'))
      await new Promise((resolve) => { setTimeout(resolve) })
      expect(container.querySelector('td[data-col-key="project"]')).toHaveTextContent('Prefix owner')
      fireEvent.input(editor, { target: { value: 'foreign-10' } })
      fireEvent.keyDown(editor, { key: 'Enter' })

      await waitFor(() =>
        expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ ticket: 'FOREIGN-10', project: 10, customer: 8 })),
      )

      unmount()
    })

    it('saves a ticket committed before the projects arrive at once, with the known list', async () => {
      mockLaterList({ ...ENTRY, customer: 7, project: 9 })
      const { container, unmount } = await renderAfterAMinute()

      const editor = editCell(container, 'ticket')
      fireEvent.input(editor, { target: { value: 'foreign-10' } })
      fireEvent.keyDown(editor, { key: 'Enter' })

      await waitFor(() =>
        expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ ticket: 'FOREIGN-10', project: 10, customer: 8 })),
      )

      unmount()
    })
  })

  it('shows the external ticket the backend mirrored, in its own column (#453)', async () => {
    mockTracking({
      entries: [{ entry: { ...DEFAULT_ENTRY, id: 1, ticket: 'OPSACME-2881', extTicket: 'ACMESUP-1067002', customer: 1, project: 4 } }],
    })
    const { getByRole, unmount } = renderTracking()

    await waitFor(() => expect(getByRole('gridcell', { name: 'ACMESUP-1067002' })).toBeInTheDocument())

    unmount()
  })

  it('hides the Ext. Ticket column entirely when no loaded row has one (#10)', async () => {
    // Both empty shapes (null and '') count as "no value".
    mockApiWith([
      { entry: DEFAULT_ENTRY }, // extTicket: null
      { entry: { ...DEFAULT_ENTRY, id: 2, start: '11:00', end: '12:00', description: 'Other', extTicket: '' } },
    ])
    const { container, getByRole, queryByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Other' })).toBeInTheDocument())

    expect(queryByRole('columnheader', { name: 'Ext. Ticket' })).toBeNull()
    expect(container.querySelector('[data-col-key="extTicket"]')).toBeNull()
    // The column is dropped from the DOM (not display:none-hidden), so the
    // grid's navigable cell count shrinks with it: 9 data columns + Actions.
    expect(getByRole('grid').getAttribute('aria-colcount')).toBe('10')

    unmount()
  })

  it('keeps the Ext. Ticket column when any loaded row has a value (#10)', async () => {
    mockApiWith([
      { entry: DEFAULT_ENTRY }, // extTicket: null — one empty row must not hide the column
      { entry: { ...DEFAULT_ENTRY, id: 2, start: '11:00', end: '12:00', extTicket: 'ACMESUP-1' } },
    ])
    const { container, getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACMESUP-1' })).toBeInTheDocument())

    expect(getByRole('columnheader', { name: 'Ext. Ticket' })).toBeInTheDocument()
    // Every row renders the cell (blank where empty) so column indices stay
    // aligned across rows: 10 data columns + Actions.
    expect(container.querySelectorAll('td[data-col-key="extTicket"]')).toHaveLength(2)
    expect(getByRole('grid').getAttribute('aria-colcount')).toBe('11')

    unmount()
  })

  it('filters the project dropdown by the row customer (cascade)', async () => {
    mockTracking({
      entries: [{ entry: { ...DEFAULT_ENTRY, customer: 7, project: 9, ticket: '', class: 0 } }],
      customers: [{ customer: { id: 7, name: 'ACME' } }],
      projects: [
        { project: { id: 9, name: 'Apollo', customer: 7, jiraId: 'APO' } },
        { project: { id: 10, name: 'Zeus', customer: 8, jiraId: 'ZEU' } },
      ],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Work' })).toBeInTheDocument())

    editCell(container, 'project') // opens the combobox (options portal to body)
    // The cascade filters the combobox to the row customer's projects.
    expect(await screen.findByRole('option', { name: 'Apollo' })).toBeInTheDocument() // customer 7's project
    expect(screen.queryByRole('option', { name: 'Zeus' })).not.toBeInTheDocument() // customer 8's is filtered out

    unmount()
  })

  it('a new row saves as a create (no id)', async () => {
    mockApi()
    postJson.mockResolvedValue({})
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    // Continue, not Add: a row that has never been saved is only posted once it is
    // bookable (customer/project/activity), and Continue clones those from the entry
    // it continues — an Add row would sit here with nothing the server accepts.
    fireEvent.click(getByRole('button', { name: 'Continue' }))
    // The new row is at the top; fill start + end (both required to save).
    let cell = editCell(container, 'start')
    fireEvent.input(cell, { target: { value: '9' } })
    fireEvent.keyDown(cell, { key: 'Enter' })
    cell = editCell(container, 'end')
    fireEvent.input(cell, { target: { value: '10' } })
    fireEvent.keyDown(cell, { key: 'Enter' })
    ;(getByRole('combobox') as HTMLElement).focus()

    await waitFor(() => {
      const call = postJson.mock.calls.find((args) => args[0] === '/tracking/save')
      expect(call).toBeTruthy()
      expect(call?.[1]).not.toHaveProperty('id') // new entry → server creates
      expect(call?.[1]).toMatchObject({ start: '09:00', end: '10:00' })
    })

    unmount()
  })

  it('Continue clones the latest entry into a new row', async () => {
    mockApi() // the one entry has customer 1 (ACME)
    const { getByRole, getAllByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Continue' }))

    // Original entry + the cloned new row both show the customer 'ACME'.
    await waitFor(() => expect(getAllByRole('gridcell', { name: 'ACME' })).toHaveLength(2))

    unmount()
  })

  it('a new row owns the keyboard cursor — Shift+Tab walks its cells, not the header (#588)', async () => {
    mockApi()
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Add entry' }))

    // Add starts editing in the new row's TICKET cell (#588 suggestion 1: the
    // ticket is what most users enter first, and it auto-derives customer and
    // project) — and pushNewRow hands the row the keyboard cursor.
    const ticketCell = container.querySelector<HTMLElement>('td[data-row-id="-1"][data-col-key="ticket"]')
    const input = ticketCell?.querySelector<HTMLInputElement>('input')
    expect(input).not.toBeNull()
    expect(document.activeElement).toBe(input)

    // Shift+Tab opens the previous editable cell's editor on the SAME row
    // (end) — never the "Datum" column heading the stale header cursor gave.
    fireEvent.keyDown(input!, { key: 'Tab', shiftKey: true })
    const endCell = container.querySelector<HTMLElement>('td[data-row-id="-1"][data-col-key="end"]')
    expect(endCell?.querySelector('input')).not.toBeNull()
    expect(endCell?.contains(document.activeElement)).toBe(true)
    expect(document.activeElement?.closest('th')).toBeNull()

    unmount()
  })

  it('Tab in the activity picker confirms the highlighted pick and moves on to description without saving (#588)', async () => {
    mockTwoActivities()
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    // Open the activity picker and filter-highlight another activity (QA).
    editCell(container, 'activity')
    const combo = await highlightActivity('QA')

    // Tab accepts the highlighted pick (like Enter would) AND walks on into the
    // description editor on the same row — the save is deferred to row-leave, so
    // the user is not stranded outside edit mode (#588 problem 2).
    fireEvent.keyDown(combo, { key: 'Tab' })
    await expectDescriptionEditor(container)
    expect(container.querySelector('td[data-col-key="activity"]')?.textContent).toContain('QA')
    expect(saveCalls()).toHaveLength(0)

    unmount()
  })

  // A select commit queues its move for the next frame. If the page is left in
  // between, unmounting saves the dirty row once; the check that frame would have
  // run must not save it a second time from the draft it still holds.
  it('leaving the page right after a Tab out of a select saves the row once (#771)', async () => {
    mockTwoActivities()
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    editCell(container, 'activity')
    fireEvent.keyDown(await highlightActivity('QA'), { key: 'Tab' })
    unmount() // before the frame the select commit queued has run

    // Let that frame and any check it queues run.
    await new Promise<void>((resolve) => { requestAnimationFrame(() => { setTimeout(resolve, 0) }) })
    expect(saveCalls()).toHaveLength(1)
  })

  // #771: the flat-grid case above pins #588 problem 2 in the layout where the
  // description sits right of the activity. The grouped view — the DEFAULT since
  // the worklog redesign — puts the time cell between them, so Tab out of the
  // activity landed in "start" and the description was two stops away; no case
  // ran in that layout, so nothing noticed.
  it('grouped view: Tab in the activity picker confirms the pick and opens the description (#771)', async () => {
    localStorage.setItem('tt-worklog-view', 'grouped')
    mockTwoActivities()
    const { container, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('tbody.worklog-day')).not.toBeNull())

    const activityPart = [...container.querySelectorAll<HTMLElement>('td[data-col-key="context"] .worklog-part')]
      .find((part) => part.textContent === 'Dev')
    expect(activityPart).toBeDefined()
    fireEvent.dblClick(activityPart!)
    fireEvent.keyDown(await highlightActivity('QA'), { key: 'Tab' })

    await expectDescriptionEditor(container)
    expect(document.activeElement?.getAttribute('aria-label')).toBe('Description')
    expect(saveCalls()).toHaveLength(0)

    unmount()
  })

  // #1078 (reported on #771): picking the activity with the arrow keys and ENTER
  // completes a new row. ENTER in a suggestion list has to do what Tab does there —
  // take the pick and open the next field — and leave the save to row-leave. It
  // saved the row on the spot instead, and only the resume after the re-key
  // brought the user back into the description.
  it.each([
    ['flat view', 'flat'],
    ['grouped view', 'grouped'],
  ])('ENTER on a picked activity opens the description without saving the new row (%s, #1078)', async (_layout, view) => {
    localStorage.setItem('tt-worklog-view', view)
    window.APP_CONFIG!.suggestTime = true
    try {
      mockTracking({
        entries: [{ entry: DEFAULT_ENTRY }],
        customers: [{ customer: { id: 1, name: 'ACME' } }, { customer: { id: 2, name: 'Other' } }],
        projects: [{ project: { id: 4, name: 'Site', customer: 1 } }, { project: { id: 5, name: 'Elsewhere', customer: 1 } }],
        activities: [{ activity: { id: 5, name: 'Dev' } }, { activity: { id: 6, name: 'QA' } }],
      })
      // Should the row save, it saves as entry 77 and the grid follows it there.
      postJson.mockResolvedValue({ result: { ...DEFAULT_ENTRY, id: 77, date: todayDmy(), activity: 6, ticket: '', description: '' } })
      const { getByTitle, container, unmount } = renderTracking()
      await waitFor(() => expect(container.querySelector('tr.tracking-row')).not.toBeNull())

      fireEvent.click(getByTitle(/Add entry/i))
      const ticket = await waitFor(() => {
        const el = container.querySelector<HTMLInputElement>('tr.tracking-row.is-new input.inline-editor')
        if (el === null || el.getAttribute('aria-label') !== 'Ticket') throw new Error('ticket editor not open')

        return el
      })
      // Ticket → customer → project → activity, each picked with ENTER.
      fireEvent.keyDown(ticket, { key: 'Tab' })
      for (const [field, pick] of [['Customer', 'AC'], ['Project', 'Si'], ['Activity', 'QA']] as const) {
        await waitFor(() => expect(document.activeElement?.getAttribute('aria-label')).toBe(field))
        const combo = await highlightActivity(pick)
        fireEvent.keyDown(combo, { key: 'Enter' })
      }

      // The select's move runs a frame later; let it, and any save it starts, run.
      await new Promise<void>((resolve) => { requestAnimationFrame(() => { setTimeout(resolve, 0) }) })
      expect(saveCalls()).toHaveLength(0)
      await waitFor(() => expect(document.activeElement?.getAttribute('aria-label')).toBe('Description'))
      expect(container.querySelector('tr.tracking-row.is-new')?.textContent).toContain('QA')

      unmount()
    } finally {
      window.APP_CONFIG!.suggestTime = false
    }
  })

  // The same holds on a saved entry: ENTER takes the pick, and the change saves
  // once the row is left, not on the keystroke.
  it('ENTER on a picked activity of a saved entry saves it only when the row is left (#1078)', async () => {
    mockTwoActivities()
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    editCell(container, 'activity')
    fireEvent.keyDown(await highlightActivity('QA'), { key: 'Enter' })
    await new Promise<void>((resolve) => { requestAnimationFrame(() => { setTimeout(resolve, 0) }) })
    expect(container.querySelector('td[data-row-id="1"][data-col-key="activity"]')?.textContent).toContain('QA')
    expect(saveCalls()).toHaveLength(0)

    getByRole('button', { name: 'Add entry' }).focus()

    await waitFor(() => expect(saveCalls()).toHaveLength(1))
    expect(saveCalls()[0]?.[1]).toMatchObject({ id: 1, activity: 6 })

    unmount()
  })

  // #1076: a ticket whose prefix maps to a project fills in customer and project
  // on commit. Tab out of that ticket then has to skip the two fields it just
  // filled and open the first one still empty (the activity), in every layout.
  // The #588/#771 walks above Tab out of an EMPTY ticket, which derives nothing,
  // so the customer is rightly next there and none of them saw this case.
  function mockMappedTicket(): void {
    mockTracking({
      entries: [{ entry: DEFAULT_ENTRY }],
      customers: [{ customer: { id: 1, name: 'ACME' } }, { customer: { id: 7, name: 'Fischer' } }],
      projects: [{ project: { id: 4, name: 'Site' } }, { project: { id: 9, name: 'Haus', customer: 7, jiraId: 'FH' } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }, { activity: { id: 6, name: 'QA' } }],
    })
    postJson.mockResolvedValue({})
  }

  // The field whose editor holds focus: a text editor and a select's search input
  // both carry the field's label.
  const focusedField = (): string | null | undefined => document.activeElement?.getAttribute('aria-label')

  it.each([
    ['flat view', 'flat', undefined],
    ['grouped view ordered by time', 'grouped', 'time'],
    ['grouped view ordered by customer', 'grouped', 'context'],
  ])('Tab out of a ticket that fills customer and project opens the activity (%s, #1076)', async (_layout, view, sort) => {
    localStorage.setItem('tt-worklog-view', view)
    if (sort !== undefined) {
      localStorage.setItem('tt-worklog-sort', sort)
    }
    mockMappedTicket()
    const { getByTitle, container, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('tr.tracking-row')).not.toBeNull())

    fireEvent.click(getByTitle(/Add entry/i))
    const ticket = await waitFor(() => {
      const el = container.querySelector<HTMLInputElement>('tr.tracking-row.is-new input.inline-editor')
      if (el === null || focusedField() !== 'Ticket') throw new Error('ticket editor not focused')

      return el
    })
    fireEvent.input(ticket, { target: { value: 'FH-1' } })
    fireEvent.keyDown(ticket, { key: 'Tab' })

    await waitFor(() => expect(focusedField()).toBe('Activity'))
    const row = container.querySelector<HTMLElement>('tr.tracking-row.is-new')!
    expect(row.textContent).toContain('Fischer')
    expect(row.textContent).toContain('Haus')
    expect(saveCalls()).toHaveLength(0)

    unmount()
  })

  it('Tab out of a ticket that maps to nothing still opens the customer (#1076)', async () => {
    mockMappedTicket()
    const { getByTitle, container, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('tr.tracking-row')).not.toBeNull())

    fireEvent.click(getByTitle(/Add entry/i))
    const ticket = await waitFor(() => {
      const el = container.querySelector<HTMLInputElement>('tr.tracking-row.is-new td[data-col-key="ticket"] input')
      if (el === null) throw new Error('ticket editor not open')

      return el
    })
    fireEvent.input(ticket, { target: { value: 'XY-1' } })
    fireEvent.keyDown(ticket, { key: 'Tab' })

    await waitFor(() => expect(focusedField()).toBe('Customer'))

    unmount()
  })

  it('Tab out of a changed ticket on an existing entry skips the re-derived customer and project (#1076)', async () => {
    mockMappedTicket()
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    const ticket = editCell(container, 'ticket')
    fireEvent.input(ticket, { target: { value: 'FH-2' } })
    fireEvent.keyDown(ticket, { key: 'Tab' })

    await waitFor(() => expect(focusedField()).toBe('Activity'))
    expect(container.querySelector('td[data-row-id="1"][data-col-key="customer"]')?.textContent).toContain('Fischer')

    unmount()
  })

  // Only a field the commit CHANGED counts as filled: an unchanged ticket re-derives
  // the customer and project the entry already holds, and Tab goes on to the
  // customer as it did before #1076.
  it('Tab out of an unchanged mapped ticket on an existing entry still opens the customer (#1076)', async () => {
    mockTracking({
      entries: [{ entry: { ...DEFAULT_ENTRY, ticket: 'FH-1', customer: 7, project: 9 } }],
      customers: [{ customer: { id: 1, name: 'ACME' } }, { customer: { id: 7, name: 'Fischer' } }],
      projects: [{ project: { id: 4, name: 'Site' } }, { project: { id: 9, name: 'Haus', customer: 7, jiraId: 'FH' } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }, { activity: { id: 6, name: 'QA' } }],
    })
    postJson.mockResolvedValue({})
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'FH-1' })).toBeInTheDocument())

    const ticket = editCell(container, 'ticket')
    fireEvent.keyDown(ticket, { key: 'Tab' })

    await waitFor(() => expect(focusedField()).toBe('Customer'))

    unmount()
  })

  // The skip is for fields a commit FILLED: a customer change clears a project of
  // another customer, and that project is the next thing to pick.
  it('Tab out of a changed customer still opens the project it cleared (#1076)', async () => {
    mockMappedTicket()
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    editCell(container, 'customer')
    fireEvent.keyDown(await highlightActivity('Fischer'), { key: 'Tab' })

    await waitFor(() => expect(focusedField()).toBe('Project'))

    unmount()
  })

  it('Prolong sets the latest entry end to now and saves it', async () => {
    mockApi()
    postJson.mockResolvedValue({})
    const { getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Prolong' }))

    await waitFor(() => {
      const call = postJson.mock.calls.find((args) => args[0] === '/tracking/save')
      expect(call).toBeTruthy()
      expect(call?.[1]).toMatchObject({ id: 1, start: '09:00' })
      expect(String((call?.[1] as Record<string, unknown> | undefined)?.end)).toMatch(/^\d{2}:\d{2}$/)
    })

    unmount()
  })

  // #936: Prolong saves the row's pending draft too, so it must drop the ext.
  // ticket of a mirrored entry whose ticket was just changed, like the inline save.
  it('Prolong drops the ext. ticket of a mirrored entry whose ticket was changed (#936)', async () => {
    mockApiWith([{ entry: { ...DEFAULT_ENTRY, class: 0, ticket: 'INT-10', extTicket: 'EXT-1' } }])
    postJson.mockResolvedValue({})
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'INT-10' })).toBeInTheDocument())

    const editor = editCell(container, 'ticket')
    fireEvent.input(editor, { target: { value: 'ext-2' } })
    fireEvent.keyDown(editor, { key: 'Tab' })
    fireEvent.click(getByRole('button', { name: 'Prolong' }))

    await waitFor(() => {
      const prolong = postJson.mock.calls.find((args) => args[0] === '/tracking/save' && (args[1] as Record<string, unknown>).ticket === 'EXT-2')
      expect(prolong?.[1]).toMatchObject({ ticket: 'EXT-2', extTicket: '' })
    })
    expect(postJson).not.toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ ticket: 'EXT-2', extTicket: 'EXT-1' }))

    unmount()
  })

  it('exposes a CSV export link for the current day range', async () => {
    mockApi()
    const { getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    expect(getByRole('link', { name: 'Export CSV' })).toHaveAttribute('href', '/export/3')

    unmount()
  })

  it('leaves a modified click on the CSV export link to the browser', async () => {
    mockApi()
    getFile.mockReset()
    getFile.mockReturnValue(new Promise(() => undefined)) // a plain click fetches the file
    const { getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())
    const link = getByRole('link', { name: 'Export CSV' })

    // fireEvent returns false when the handler cancelled the browser's default.
    for (const modified of [{ ctrlKey: true }, { metaKey: true }, { shiftKey: true }, { button: 1 }]) {
      expect(fireEvent.click(link, modified)).toBe(true)
    }
    expect(getFile).not.toHaveBeenCalled()

    expect(fireEvent.click(link)).toBe(false)
    expect(getFile).toHaveBeenCalledWith('/export/3')

    unmount()
  })

  // The browser saves the file from a link in the page, and reads the blob URL
  // after the click returns: a URL revoked at once can leave an empty download.
  it('downloads the CSV export from a link in the page, and keeps its blob URL past the click', async () => {
    mockApi()
    getFile.mockReset()
    getFile.mockResolvedValue({ blob: new Blob(['a;b']), filename: 'export.csv' })
    const created = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:export')
    const revoked = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {})
    const clicks: { connected: boolean; download: string; revokedBefore: boolean }[] = []
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
      clicks.push({ connected: this.isConnected, download: this.download, revokedBefore: revoked.mock.calls.length > 0 })
    })
    const { getByRole, unmount } = renderTracking()
    try {
      await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())
      fireEvent.click(getByRole('link', { name: 'Export CSV' }))
      await waitFor(() => expect(clicks).toHaveLength(1))

      expect(clicks[0]).toEqual({ connected: true, download: 'export.csv', revokedBefore: false })
      expect(revoked).not.toHaveBeenCalled()
      expect(document.querySelector('a[href="blob:export"]')).toBeNull()
    } finally {
      unmount()
      created.mockRestore()
      revoked.mockRestore()
      click.mockRestore()
    }
  })

  it('clears the error of a failed CSV export when the next one starts', async () => {
    mockApi()
    getFile.mockReset()
    const { ApiError } = await import('../api/client')
    getFile.mockRejectedValueOnce(Object.assign(new ApiError(500, 'Export failed.'), { status: 500, message: 'Export failed.' }))
    getFile.mockReturnValueOnce(new Promise(() => undefined)) // the retry is still running
    const { getByRole, queryByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    fireEvent.click(getByRole('link', { name: 'Export CSV' }))
    await waitFor(() => expect(getByRole('alert')).toHaveTextContent('Export failed.'))
    fireEvent.click(getByRole('link', { name: 'Export CSV' }))

    await waitFor(() => expect(queryByRole('alert')).toBeNull())
    expect(getFile).toHaveBeenCalledTimes(2)

    unmount()
  })

  it('Alt+P prolongs the latest entry from the keyboard', async () => {
    mockApi()
    postJson.mockResolvedValue({})
    const { getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    fireEvent.keyDown(document, { key: 'p', altKey: true })

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ id: 1 })))

    unmount()
  })

  it('Alt+P prolongs the latest HUMAN entry, never an agent twin sorting first (ADR-025)', async () => {
    // Newest-first: the agent twin (same start, later end) comes back first. Prolong
    // must still target the person's own entry, not rewrite the machine's walltime.
    mockTracking({
      entries: [
        { entry: { ...DEFAULT_ENTRY, id: 2, start: '09:00', end: '11:00', description: 'AgentTwin', class: 0, source: 'agent', estimated: false } },
        { entry: { ...DEFAULT_ENTRY, id: 1, start: '09:00', end: '10:00', description: 'HumanWork', class: 0, source: 'human', estimated: true } },
      ],
      customers: [{ customer: { id: 1, name: 'ACME' } }],
      projects: [{ project: { id: 4, name: 'Site' } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    postJson.mockResolvedValue({})
    const { getByRole, unmount } = renderTracking()
    // The estimated badge joins the description cell's accessible name, so match on the text.
    await waitFor(() => expect(getByRole('gridcell', { name: /HumanWork/ })).toBeInTheDocument())

    fireEvent.keyDown(document, { key: 'p', altKey: true })

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ id: 1 })))
    expect(postJson).not.toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ id: 2 }))

    unmount()
  })

  it('renders the ticket as a link to its ticket system', async () => {
    mockTracking({
      entries: [{ entry: { ...DEFAULT_ENTRY, customer: 7, project: 9, ticket: 'APO-42', class: 0 } }],
      customers: [{ customer: { id: 7, name: 'ACME' } }],
      projects: [{ project: { id: 9, name: 'Apollo', customer: 7, jiraId: 'APO', ticket_system: 2 } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
      ticketSystems: [{ ticketSystem: { id: 2, name: 'Jira', ticketUrl: 'https://jira/browse/%s' } }],
    })
    const { getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Work' })).toBeInTheDocument())

    expect(getByRole('link', { name: 'APO-42' })).toHaveAttribute('href', 'https://jira/browse/APO-42')

    unmount()
  })

  // #896: without a configured ticket URL there is nothing to link to; the
  // former fallback pointed at a retired host. Covers both a project without a
  // ticket system and a ticket system whose ticket URL is empty, in both views.
  it.each([
    ['flat', 'no ticket system', undefined],
    ['flat', 'an empty ticket URL', 2],
    ['grouped', 'no ticket system', undefined],
    ['grouped', 'an empty ticket URL', 2],
  ])('renders the ticket as plain text in the %s view for a project with %s', async (view, _case, ticketSystem) => {
    localStorage.setItem('tt-worklog-view', view)
    mockTracking({
      entries: [{ entry: { ...DEFAULT_ENTRY, customer: 7, project: 9, ticket: 'APO-42', class: 0 } }],
      customers: [{ customer: { id: 7, name: 'ACME' } }],
      projects: [{ project: { id: 9, name: 'Apollo', customer: 7, jiraId: 'APO', ticket_system: ticketSystem } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
      ticketSystems: [{ ticketSystem: { id: 2, name: 'Jira', ticketUrl: '' } }],
    })
    const { container, queryByRole, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('.ticket-text')).toHaveTextContent('APO-42'))

    expect(queryByRole('link', { name: 'APO-42' })).toBeNull()
    expect(container.querySelector('a[href*="APO-42"]')).toBeNull()

    unmount()
  })

  it('Alt+I without a cursor row summarizes the latest HUMAN entry, not an agent twin sorting first (ADR-025)', async () => {
    mockTracking({
      entries: [
        { entry: { ...DEFAULT_ENTRY, id: 2, start: '09:00', end: '11:00', description: 'AgentTwin', class: 0, source: 'agent', estimated: false } },
        { entry: { ...DEFAULT_ENTRY, id: 1, start: '09:00', end: '10:00', description: 'HumanWork', class: 0, source: 'human', estimated: false } },
      ],
      customers: [{ customer: { id: 1, name: 'ACME' } }],
      projects: [{ project: { id: 4, name: 'Site' } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
      summary: {
        customer: { scope: 'customer', name: 'ACME', entries: 1, total: 60, own: 60, estimation: 0 },
        project: { scope: 'project', name: 'Site', entries: 1, total: 60, own: 60, estimation: 0 },
        activity: { scope: 'activity', name: 'Dev', entries: 1, total: 60, own: 60, estimation: 0 },
        ticket: { scope: 'ticket', name: 'ABC-1', entries: 1, total: 60, own: 60, estimation: 0 },
        estimate: { estimation: 0, booked_total: 60, percent: 0, status: 'ok' },
        warnings: [],
      },
    })
    const { getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'HumanWork' })).toBeInTheDocument())

    // No cell is focused, so Alt+I falls back to the latest entry.
    fireEvent.keyDown(document, { key: 'i', altKey: true })

    await waitFor(() => expect(getJson).toHaveBeenCalledWith('/api/v2/entries/1/summary'))
    expect(getJson).not.toHaveBeenCalledWith('/api/v2/entries/2/summary')

    unmount()
  })

  it('Alt+I fetches the v2 entry summary and shows it', async () => {
    mockTracking({
      entries: [{ entry: DEFAULT_ENTRY }],
      customers: [{ customer: { id: 1, name: 'ACME' } }],
      projects: [{ project: { id: 4, name: 'Site' } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
      summary: {
        customer: { scope: 'customer', name: 'ACME', entries: 5, total: 300, own: 120, estimation: 0 },
        project: { scope: 'project', name: 'Site', entries: 3, total: 180, own: 90, estimation: 600 },
        activity: { scope: 'activity', name: 'Dev', entries: 2, total: 120, own: 60, estimation: 0 },
        ticket: { scope: 'ticket', name: 'ABC-1', entries: 1, total: 60, own: 60, estimation: 0 },
        estimate: { estimation: 600, booked_total: 180, percent: 30, status: 'ok' },
        warnings: [],
      },
    })
    const { getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Work' })).toBeInTheDocument())

    fireEvent.keyDown(document, { key: 'i', altKey: true })

    await waitFor(() => expect(getJson).toHaveBeenCalledWith('/api/v2/entries/1/summary'))
    // The summary dialog is portalled to document.body → query via screen.
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('ACME')).toBeInTheDocument()
    expect(within(dialog).getByText('Site')).toBeInTheDocument()
    expect(within(dialog).getByText('Dev')).toBeInTheDocument()
    // estimation shown for the project scope (600 min → 10:00).
    expect(within(dialog).getByText('10:00')).toBeInTheDocument()

    unmount()
  })

  it('sorts fetched entries newest-first regardless of server order', async () => {
    mockTracking({
      entries: [
        { entry: { ...DEFAULT_ENTRY, id: 1, date: '14/06/2026', start: '09:00', description: 'Oldest', class: 0 } },
        { entry: { ...DEFAULT_ENTRY, id: 2, date: '16/06/2026', start: '10:00', description: 'Newest', class: 0 } },
        { entry: { ...DEFAULT_ENTRY, id: 3, date: '15/06/2026', start: '14:00', description: 'Middle', class: 0 } },
      ],
      customers: [{ customer: { id: 1, name: 'ACME' } }],
      projects: [{ project: { id: 4, name: 'Site' } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    const { container, getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Newest' })).toBeInTheDocument())

    // Dates render in ISO (yyyy-mm-dd) at full width; read the full-date span
    // rather than the whole cell's concatenated text.
    const dates = Array.from(container.querySelectorAll('tbody tr td[data-col-key="date"] .dt-full')).map((el) => el.textContent)
    expect(dates).toEqual(['2026-06-16', '2026-06-15', '2026-06-14'])

    // The compact rung keeps identifying information: two-digit day+month in
    // local order, always zero-padded, never weekday-only or a bare
    // day-of-month (issue #520).
    const compacts = Array.from(container.querySelectorAll('tbody tr td[data-col-key="date"] .dt-compact')).map((el) => el.textContent)
    expect(compacts).toEqual(['06/16', '06/15', '06/14'])

    unmount()
  })

  it('keeps compact date rungs in the selected local date order', async () => {
    setDateFormat({ mode: 'custom', pattern: 'DD.MM.YYYY' })
    mockTracking({
      entries: [
        { entry: { ...DEFAULT_ENTRY, id: 1, date: '16/06/2026', start: '10:00', description: 'Custom date', class: 0 } },
      ],
      customers: [{ customer: { id: 1, name: 'ACME' } }],
      projects: [{ project: { id: 4, name: 'Site' } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    const { container, getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Custom date' })).toBeInTheDocument())

    const dateCell = container.querySelector('tbody tr td[data-col-key="date"]')
    expect(dateCell?.querySelector('.dt-full')).toHaveTextContent('16.06.2026')
    expect(dateCell?.querySelector('.dt-compact')).toHaveTextContent('16.06.')
    expect(dateCell).toHaveAttribute('title', '16.06.2026')

    unmount()
  })

  it('keeps reduced date and action headers accessible while showing icon headers', async () => {
    mockApi()
    const { container, getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Work' })).toBeInTheDocument())

    const table = container.querySelector('table.tracking-table')
    table?.classList.add('is-thin-2', 'is-thin-3')

    const dateHeader = getByRole('columnheader', { name: 'Date' })
    const actionsHeader = getByRole('columnheader', { name: 'Actions' })
    expect(dateHeader.querySelector('.th-icon')).toHaveAttribute('aria-hidden', 'true')
    expect(actionsHeader.querySelector('.th-icon')).toHaveAttribute('aria-hidden', 'true')

    unmount()
  })

  it('Continue clones the keyboard-cursor row (incl. ticket), not the top row', async () => {
    mockTracking({
      entries: [
        { entry: { ...DEFAULT_ENTRY, id: 1, date: '16/06/2026', ticket: 'ABC-1', customer: 1, project: 4 } },
        { entry: { ...DEFAULT_ENTRY, id: 2, date: '15/06/2026', ticket: 'XYZ-9', customer: 2, project: 5 } },
      ],
      customers: [{ customer: { id: 1, name: 'ACME' } }, { customer: { id: 2, name: 'BroCorp' } }],
      projects: [{ project: { id: 4, name: 'Site', customer: 1 } }, { project: { id: 5, name: 'App', customer: 2 } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    const { container, getByRole, getAllByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'BroCorp' })).toBeInTheDocument())

    // Cursor on the 2nd (older, XYZ-9/BroCorp) row, then Continue via Alt+C
    // (the cursor-row shortcut; the per-row icons clone their own row instead).
    focusBodyRow(container, 1)
    fireEvent.keyDown(document.body, { key: 'c', altKey: true })

    // The cloned new row carries the cursor row's customer + ticket (not ABC-1/ACME).
    await waitFor(() => expect(getAllByRole('gridcell', { name: 'BroCorp' })).toHaveLength(2))
    const xyzTickets = Array.from(container.querySelectorAll('td[data-col-key="ticket"]')).filter((cell) => cell.textContent === 'XYZ-9')
    expect(xyzTickets).toHaveLength(2)

    unmount()
  })

  it('Alt+I summarizes the keyboard-cursor row, not the top row', async () => {
    mockTracking({
      entries: [
        { entry: { ...DEFAULT_ENTRY, id: 1, date: '16/06/2026', description: 'Top' } },
        { entry: { ...DEFAULT_ENTRY, id: 2, date: '15/06/2026', description: 'Second' } },
      ],
      customers: [{ customer: { id: 1, name: 'ACME' } }],
      projects: [{ project: { id: 4, name: 'Site' } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    const { container, getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Second' })).toBeInTheDocument())

    focusBodyRow(container, 1) // cursor on the 2nd row (id 2)
    fireEvent.keyDown(document, { key: 'i', altKey: true })

    await waitFor(() => expect(getJson).toHaveBeenCalledWith('/api/v2/entries/2/summary'))

    unmount()
  })

  it('normalizes a terse start time in the cell on commit (1300 → 13:00)', async () => {
    // An incomplete row (no customer) won't auto-save, so the normalized draft
    // value stays visible instead of being reverted by a save+refetch.
    mockTracking({
      entries: [{ entry: { ...DEFAULT_ENTRY, customer: 0, class: 0 } }],
      customers: [{ customer: { id: 1, name: 'ACME' } }],
      projects: [{ project: { id: 4, name: 'Site' } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Work' })).toBeInTheDocument())

    const startEditor = editCell(container, 'start')
    fireEvent.input(startEditor, { target: { value: '1300' } })
    fireEvent.keyDown(startEditor, { key: 'Enter' })

    await waitFor(() => expect(getByRole('gridcell', { name: '13:00' })).toBeInTheDocument())

    unmount()
  })

  it('opens the bulk-entry modal from the toolbar', async () => {
    mockApi()
    const { getByRole, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Work' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: /Bulk entry/i }))

    // The bulk-entry form (portalled dialog) appears without leaving the grid.
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText(/Bulk entry/i)).toBeInTheDocument()

    unmount()
  })

  it('Add inherits the latest end only when the latest entry is from today (suggest-time on)', async () => {
    window.APP_CONFIG!.suggestTime = true
    try {
      mockApiWith([{ entry: { ...DEFAULT_ENTRY, date: todayDmy(), end: '10:30', class: 0 } }])
      const { getByRole, container, unmount } = renderTracking()
      await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

      fireEvent.click(getByRole('button', { name: 'Add entry' }))
      // The latest entry is from today → the new row's start inherits its end.
      await waitFor(() => expect(container.querySelector('tbody td[data-col-key="start"]')?.textContent).toBe('10:30'))

      unmount()
    } finally {
      window.APP_CONFIG!.suggestTime = false
    }
  })

  it('Add inherits the end of the latest HUMAN entry, not an agent twin sorting first (ADR-025)', async () => {
    window.APP_CONFIG!.suggestTime = true
    try {
      // Newest-first: the agent twin (same start, later end) is entries[0].
      mockApiWith([
        { entry: { ...DEFAULT_ENTRY, id: 2, date: todayDmy(), start: '09:00', end: '11:00', class: 0, source: 'agent', estimated: false } },
        { entry: { ...DEFAULT_ENTRY, id: 1, date: todayDmy(), start: '09:00', end: '10:30', class: 0, source: 'human', estimated: false } },
      ])
      const { getAllByRole, getByRole, container, unmount } = renderTracking()
      await waitFor(() => expect(getAllByRole('gridcell', { name: 'ABC-1' })).toHaveLength(2))

      fireEvent.click(getByRole('button', { name: 'Add entry' }))
      await waitFor(() => expect(container.querySelector('tbody td[data-col-key="start"]')?.textContent).toBe('10:30'))

      unmount()
    } finally {
      window.APP_CONFIG!.suggestTime = false
    }
  })

  it('Add starts at the current time when the latest entry is from a prior day (suggest-time on)', async () => {
    window.APP_CONFIG!.suggestTime = true
    try {
      mockApiWith([{ entry: { ...DEFAULT_ENTRY, date: '01/01/2020', end: '10:30', class: 0 } }])
      const { getByRole, container, unmount } = renderTracking()
      await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

      fireEvent.click(getByRole('button', { name: 'Add entry' }))
      // A fresh day must NOT inherit the prior day's end — it starts at the current time.
      await waitFor(() => expect(container.querySelector('tbody td[data-col-key="start"]')?.textContent).toMatch(/^\d{2}:\d{2}$/))
      expect(container.querySelector('tbody td[data-col-key="start"]')?.textContent).not.toBe('10:30')

      unmount()
    } finally {
      window.APP_CONFIG!.suggestTime = false
    }
  })

  it('shows the save + reset actions on an unsaved new row, but not on a clean saved row', async () => {
    mockApi()
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    // The saved, untouched row keeps both unsaved actions in their reserved (hidden) slots.
    const savedRow = container.querySelector('tbody tr.tracking-row')!
    expect(savedRow.querySelector('.is-unsaved')!.classList.contains('action-slot-hidden')).toBe(true)
    expect(savedRow.querySelector('.is-reset')!.classList.contains('action-slot-hidden')).toBe(true)

    fireEvent.click(getByRole('button', { name: 'Add entry' }))
    // The new row is prepended; its save + reset actions are visible immediately.
    const newRow = container.querySelector('tbody tr.tracking-row')!
    expect(newRow.classList.contains('is-new')).toBe(true)
    expect(newRow.querySelector('.is-unsaved')!.classList.contains('action-slot-hidden')).toBe(false)
    expect(newRow.querySelector('.is-reset')!.classList.contains('action-slot-hidden')).toBe(false)

    unmount()
  })

  it('reset removes an unsaved new row without calling delete', async () => {
    mockApi()
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())
    const rowCount = (): number => container.querySelectorAll('tbody tr.tracking-row').length
    const initial = rowCount()

    fireEvent.click(getByRole('button', { name: 'Add entry' }))
    expect(rowCount()).toBe(initial + 1)

    // Discarding the new row drops it client-side — no /tracking/delete with a temp id.
    fireEvent.click(container.querySelector<HTMLElement>('tbody tr.tracking-row .is-reset')!)

    await waitFor(() => expect(rowCount()).toBe(initial))
    expect(postForm).not.toHaveBeenCalledWith('/tracking/delete', expect.anything())

    unmount()
  })

  it('reset reverts an edited existing row to its DB value without saving', async () => {
    // An incomplete row (no customer) won't auto-save, so the edit stays pending.
    mockApiWith([{ entry: { ...DEFAULT_ENTRY, customer: 0, class: 0 } }])
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Work' })).toBeInTheDocument())

    const descEditor = editCell(container, 'description')
    fireEvent.input(descEditor, { target: { value: 'changed' } })
    fireEvent.keyDown(descEditor, { key: 'Enter' })
    await waitFor(() => expect(getByRole('gridcell', { name: 'changed' })).toBeInTheDocument())

    // Reset throws the edit away: the cell shows the saved value and nothing is POSTed.
    fireEvent.click(container.querySelector<HTMLElement>('tbody tr.tracking-row .is-reset')!)

    await waitFor(() => expect(getByRole('gridcell', { name: 'Work' })).toBeInTheDocument())
    expect(postJson).not.toHaveBeenCalledWith('/tracking/save', expect.anything())

    unmount()
  })

  it('refetches the entries from Alt+R and from the tool line', async () => {
    // Both paths, because for a while only the shortcut was left: the button was
    // dropped when the tool line was rebuilt, which took the action away from
    // anyone working with a pointer or a touch screen.
    mockApi()
    const { getByRole, getByTitle, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())
    const entryFetches = (): number => getJson.mock.calls.filter((args) => String(args[0]).startsWith('/getData/days/')).length

    const beforeShortcut = entryFetches()
    fireEvent.keyDown(document, { key: 'r', altKey: true })
    await waitFor(() => expect(entryFetches()).toBeGreaterThan(beforeShortcut))

    const beforeClick = entryFetches()
    fireEvent.click(getByTitle(/Refresh/i))
    await waitFor(() => expect(entryFetches()).toBeGreaterThan(beforeClick))

    unmount()
  })

  it('the picker offers only active customers (inactive ones are hidden)', async () => {
    mockTracking({
      entries: [{ entry: DEFAULT_ENTRY }],
      customers: [
        { customer: { id: 1, name: 'ACME', active: true } },
        { customer: { id: 7, name: 'OldCo', active: false } },
      ],
      projects: [{ project: { id: 4, name: 'Site', customer: 1, active: true } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    // Add a row (editing starts in its ticket cell), then open its customer picker.
    fireEvent.click(getByRole('button', { name: 'Add entry' }))
    editCell(container, 'customer')
    await waitFor(() => expect(document.querySelectorAll('.combobox-content .combobox-item').length).toBeGreaterThan(0))
    const labels = [...document.querySelectorAll('.combobox-content .combobox-item')].map((el) => el.textContent ?? '')
    expect(labels.some((label) => label.includes('ACME'))).toBe(true)
    expect(labels.some((label) => label.includes('OldCo'))).toBe(false)

    unmount()
  })

  it('keeps an existing entry\'s deactivated project selectable in its picker', async () => {
    mockTracking({
      entries: [{ entry: { ...DEFAULT_ENTRY, customer: 1, project: 9 } }],
      customers: [{ customer: { id: 1, name: 'ACME', active: true } }],
      projects: [
        { project: { id: 4, name: 'Site', customer: 1, active: true } },
        { project: { id: 9, name: 'Legacy', customer: 1, active: false } }, // the entry's now-inactive project
      ],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    // The existing entry's project picker shows active projects PLUS its current (inactive) one.
    editCell(container, 'project')
    await waitFor(() => expect(document.querySelectorAll('.combobox-content .combobox-item').length).toBeGreaterThan(0))
    const labels = [...document.querySelectorAll('.combobox-content .combobox-item')].map((el) => el.textContent ?? '')
    expect(labels.some((label) => label.includes('Site'))).toBe(true)
    expect(labels.some((label) => label.includes('Legacy'))).toBe(true)

    unmount()
  })

  it('Add pre-fills the end to now when the suggested span lies in the past (suggest-time on, #588)', async () => {
    window.APP_CONFIG!.suggestTime = true
    window.APP_CONFIG!.minEntryDuration = 15
    try {
      // Latest entry from today ends 10:30 → start inherits 10:30. The frozen clock
      // reads 12:00 (past the start), so end = max(now, start + 15) = 12:00 — the
      // v4-parity "previous end → now" span (#588).
      mockApiWith([{ entry: { ...DEFAULT_ENTRY, date: todayDmy(), end: '10:30', class: 0 } }])
      const { getByRole, container, unmount } = renderTracking()
      await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

      fireEvent.click(getByRole('button', { name: 'Add entry' }))
      await waitFor(() => expect(container.querySelector('tbody td[data-col-key="start"]')?.textContent).toBe('10:30'))
      expect(container.querySelector('tbody td[data-col-key="end"]')?.textContent).toBe('12:00')

      unmount()
    } finally {
      window.APP_CONFIG!.suggestTime = false
      window.APP_CONFIG!.minEntryDuration = 5
    }
  })

  it('Add keeps end = start + minimum when the suggested start is not in the past (suggest-time on)', async () => {
    window.APP_CONFIG!.suggestTime = true
    window.APP_CONFIG!.minEntryDuration = 15
    try {
      // Today's last entry ends 13:30 — after the frozen 12:00 clock — so the
      // "extend to now" rule must not fire: end stays start + minimum.
      mockApiWith([{ entry: { ...DEFAULT_ENTRY, date: todayDmy(), start: '13:00', end: '13:30', class: 0 } }])
      const { getByRole, container, unmount } = renderTracking()
      await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

      fireEvent.click(getByRole('button', { name: 'Add entry' }))
      await waitFor(() => expect(container.querySelector('tbody td[data-col-key="start"]')?.textContent).toBe('13:30'))
      expect(container.querySelector('tbody td[data-col-key="end"]')?.textContent).toBe('13:45')

      unmount()
    } finally {
      window.APP_CONFIG!.suggestTime = false
      window.APP_CONFIG!.minEntryDuration = 5
    }
  })

  it('Add with a zero minimum still pre-fills the end to now (suggest-time on, #588)', async () => {
    window.APP_CONFIG!.suggestTime = true
    window.APP_CONFIG!.minEntryDuration = 0
    try {
      // minEntryDuration=0 degrades to end = max(now, start): the frozen 12:00 is
      // past the inherited 10:30 start, so the end still pre-fills to now.
      mockApiWith([{ entry: { ...DEFAULT_ENTRY, date: todayDmy(), end: '10:30', class: 0 } }])
      const { getByRole, container, unmount } = renderTracking()
      await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

      fireEvent.click(getByRole('button', { name: 'Add entry' }))
      await waitFor(() => expect(container.querySelector('tbody td[data-col-key="start"]')?.textContent).toBe('10:30'))
      expect(container.querySelector('tbody td[data-col-key="end"]')?.textContent).toBe('12:00')

      unmount()
    } finally {
      window.APP_CONFIG!.suggestTime = false
      window.APP_CONFIG!.minEntryDuration = 5
    }
  })

  // #1077: v4 rounded every time it took from the clock to the nearest 5 minutes
  // (round5/roundTime in the ExtJS Tracking.js: a remainder of 3 or 4 minutes
  // rounds up, 0–2 down); the rewrite prefilled the exact minute. The frozen 12:00
  // the cases above run at is already round, so none of them could see it.
  it.each([
    // [action, clock, end of today's last entry (null: none today), start, end]
    ['Add entry', '11:19', null, '11:20', '11:25'],
    ['Add entry', '11:22', null, '11:20', '11:25'],
    ['Add entry', '11:23', null, '11:25', '11:30'],
    ['Add entry', '11:58', null, '12:00', '12:05'],
    // Rounding up would reach 24:00, which is no time of day: round down instead,
    // so the row keeps room for an end after its start.
    ['Add entry', '23:58', null, '23:55', '23:59'],
    ['Add entry', '11:22', '10:30', '10:30', '11:20'],
    ['Add entry', '11:23', '10:30', '10:30', '11:25'],
    ['Continue', '11:22', null, '11:20', '11:25'],
  ])('%s at %s (today\'s last end %s) prefills start %s and end %s (suggest-time on, #1077)', async (action, clock, todaysLastEnd, start, end) => {
    vi.setSystemTime(new Date(`2024-01-15T${clock}:40`))
    window.APP_CONFIG!.suggestTime = true
    try {
      mockApiWith([{ entry: todaysLastEnd === null ? DEFAULT_ENTRY : { ...DEFAULT_ENTRY, date: todayDmy(), end: todaysLastEnd, class: 0 } }])
      const view = renderTracking()
      await waitFor(() => expect(view.getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

      fireEvent.click(view.getByRole('button', { name: action }))
      const newRowTime = (key: string): string | undefined => view.container.querySelector(`tr.tracking-row.is-new td[data-col-key="${key}"]`)?.textContent ?? undefined
      await waitFor(() => expect([newRowTime('start'), newRowTime('end')]).toEqual([start, end]))

      view.unmount()
    } finally {
      window.APP_CONFIG!.suggestTime = false
    }
  })

  // Renders one entry starting at `start` and clicks Prolong at `clock`.
  async function prolongAt(clock: string, start: string, end: string): Promise<ReturnType<typeof renderTracking>> {
    vi.setSystemTime(new Date(`2024-01-15T${clock}:40`))
    mockApiWith([{ entry: { ...DEFAULT_ENTRY, start, end } }])
    postJson.mockResolvedValue({})
    const view = renderTracking()
    await waitFor(() => expect(view.getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())
    fireEvent.click(view.getByRole('button', { name: 'Prolong' }))

    return view
  }

  it.each([
    // [clock, entry start, entry end, saved end]
    ['11:22', '09:00', '10:30', '11:20'],
    // The rounded 11:20 is not after the start (equal, then below it), so the
    // exact minute is saved.
    ['11:21', '11:20', '11:25', '11:21'],
    ['11:22', '11:21', '11:25', '11:22'],
  ])('Prolong at %s on an entry starting at %s (ending %s) saves the end %s (#1077)', async (clock, start, end, savedEnd) => {
    const view = await prolongAt(clock, start, end)

    await waitFor(() => expect(saveCalls()[0]?.[1]).toMatchObject({ id: 1, start, end: savedEnd }))

    view.unmount()
  })

  // Neither the rounded nor the exact minute lies after the start: an end there
  // would be refused by the server (start after end) or would shorten the entry.
  it.each(['11:19', '11:20'])('Prolong at %s on an entry starting at 11:20 saves nothing and says why (#1077)', async (clock) => {
    const view = await prolongAt(clock, '11:20', '11:25')

    expect(await view.findByRole('alert')).toHaveTextContent('Cannot prolong: the current time is not after the entry\'s start time.')
    expect(saveCalls()).toHaveLength(0)

    view.unmount()
  })

  it('Add continues from today\'s last end even when a future-dated entry sorts above it (suggest-time on)', async () => {
    window.APP_CONFIG!.suggestTime = true
    try {
      // With show-future, a future-dated entry is the newest in the list — but the
      // start must continue from the TARGET day's (today's) last end, not from a
      // day the entry isn't added to.
      mockApiWith([
        { entry: { ...DEFAULT_ENTRY, id: 2, date: tomorrowDmy(), start: '09:00', end: '09:30', class: 0 } },
        { entry: { ...DEFAULT_ENTRY, id: 1, date: todayDmy(), end: '10:30', class: 0 } },
      ])
      const { getByRole, container, unmount } = renderTracking()
      await waitFor(() => expect(getByRole('gridcell', { name: '10:30' })).toBeInTheDocument())

      fireEvent.click(getByRole('button', { name: 'Add entry' }))
      await waitFor(() => expect(container.querySelector('tbody td[data-col-key="start"]')?.textContent).toBe('10:30'))

      unmount()
    } finally {
      window.APP_CONFIG!.suggestTime = false
    }
  })

  it('Continue saves the pre-filled entry on commit even though nothing was edited (#495)', async () => {
    window.APP_CONFIG!.suggestTime = true
    window.APP_CONFIG!.minEntryDuration = 15
    try {
      // A saved entry from today ending 10:30 → Continue seeds start 10:30 and
      // end max(now, 10:45) = 12:00 (frozen clock).
      mockApiWith([{ entry: { ...DEFAULT_ENTRY, date: todayDmy(), end: '10:30', class: 0 } }])
      postJson.mockResolvedValue({})
      const { getByRole, container, unmount } = renderTracking()
      await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

      // Continue → a new row pre-filled with the source's customer/project/activity/
      // ticket/description and suggested times. Editing starts in the DESCRIPTION
      // column (#588) — the one field a continued entry usually changes; everything
      // else is inherited. The draft equals its seed (nothing edited) — the case
      // that used to be dropped as a no-op.
      fireEvent.click(getByRole('button', { name: 'Continue' }))
      const descInput = await waitFor(() => {
        const el = container.querySelector<HTMLInputElement>('tbody td[data-col-key="description"] input')
        if (el === null) throw new Error('description editor not open on the Continue row')

        return el
      })
      expect(descInput.value).toBe('Work')

      // Commit the description cell with its seeded value unchanged — the draft
      // still equals its seed (the #495 case), and the complete new row must SAVE.
      fireEvent.keyDown(descInput, { key: 'Enter' })

      await waitFor(() =>
        expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({
          customer: 1, project: 4, activity: 5, ticket: 'ABC-1', start: '10:30', end: '12:00',
        })),
      )
      // A brand-new entry carries no id in the save payload.
      expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.not.objectContaining({ id: expect.anything() }))

      unmount()
    } finally {
      window.APP_CONFIG!.suggestTime = false
      window.APP_CONFIG!.minEntryDuration = 5
    }
  })

  // #898: on a project with an internal Jira key a mirrored entry carries the
  // internal key as its ticket and the external one as extTicket. A continued
  // entry that dropped extTicket made the backend treat the internal key as an
  // external ticket and create a second internal issue for it.
  it('Continue on a mirrored entry carries its ext. ticket into the save (#898)', async () => {
    window.APP_CONFIG!.suggestTime = true
    window.APP_CONFIG!.minEntryDuration = 15
    try {
      mockApiWith([{ entry: { ...DEFAULT_ENTRY, date: todayDmy(), end: '10:30', class: 0, ticket: 'INT-10', extTicket: 'EXT-1' } }])
      postJson.mockResolvedValue({})
      const { getByRole, container, unmount } = renderTracking()
      await waitFor(() => expect(getByRole('gridcell', { name: 'INT-10' })).toBeInTheDocument())

      fireEvent.click(getByRole('button', { name: 'Continue' }))
      const descInput = await waitFor(() => {
        const el = container.querySelector<HTMLInputElement>('tbody td[data-col-key="description"] input')
        if (el === null) throw new Error('description editor not open on the Continue row')

        return el
      })
      fireEvent.keyDown(descInput, { key: 'Enter' })

      await waitFor(() =>
        expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({
          ticket: 'INT-10', extTicket: 'EXT-1', start: '10:30', end: '12:00',
        })),
      )

      unmount()
    } finally {
      window.APP_CONFIG!.suggestTime = false
      window.APP_CONFIG!.minEntryDuration = 5
    }
  })

  // #936: the ext. ticket names the external ticket the internal one mirrors. Once
  // the user types another ticket it no longer applies; sending it along made the
  // backend look the old mirror up and put the old internal key back.
  describe('saving a mirrored entry (INT-10 mirrors EXT-1) (#936)', () => {
    async function editMirroredEntry(column: string, value: string): Promise<void> {
      mockApiWith([{ entry: { ...DEFAULT_ENTRY, class: 0, ticket: 'INT-10', extTicket: 'EXT-1' } }])
      postJson.mockResolvedValue({})
      const { getByRole, container, unmount } = renderTracking()
      await waitFor(() => expect(getByRole('gridcell', { name: 'INT-10' })).toBeInTheDocument())

      const editor = editCell(container, column)
      fireEvent.input(editor, { target: { value } })
      fireEvent.keyDown(editor, { key: 'Enter' })
      await waitFor(() => expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.anything()))
      unmount()
    }

    it.each([
      ['a changed ticket drops it', 'ticket', 'ext-2', { extTicket: '' }],
      ['a re-typed ticket in other case or with spaces keeps it', 'ticket', ' int-10 ', { extTicket: 'EXT-1' }],
      ['an unchanged ticket keeps it', 'description', 'Changed description', { ticket: 'INT-10', extTicket: 'EXT-1' }],
    ])('%s', async (_case, column, value, expected) => {
      await editMirroredEntry(column, value)

      expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining(expected))
    })
  })

  // A save re-keys a new row (temp id → server id): the temp row unmounts and the
  // persisted entry renders as a fresh row. Without the resume, that ended the edit
  // session and stranded focus on <body> (#588 — "leaves inline edit mode after
  // save"). The mock save must land the persisted entry in the refetch too, or the
  // reconciling refetch would drop it again and there'd be no row to resume on.
  function mockRekeyedSave(entriesList: unknown[], saved: Record<string, unknown>): void {
    postJson.mockImplementation(() => {
      entriesList.push({ entry: { ...saved, worklog: null, extTicket: null } })

      return Promise.resolve({ result: saved })
    })
  }

  it('an Enter-save that persists a new row keeps the edit session in the description column (#588)', async () => {
    const entriesList: unknown[] = [{ entry: { ...DEFAULT_ENTRY, date: todayDmy(), end: '10:30', class: 0 } }]
    mockTracking({
      entries: entriesList,
      customers: [{ customer: { id: 1, name: 'ACME' } }],
      projects: [{ project: { id: 4, name: 'Site' } }],
      activities: [{ activity: { id: 5, name: 'Dev' } }],
    })
    mockRekeyedSave(entriesList, {
      id: 77, date: todayDmy(), start: '09:00', end: '09:30', user: 3, customer: 1, project: 4,
      activity: 5, duration: '0:30', durationMinutes: 30, class: 0, ticket: 'ABC-1', description: 'Work',
    })
    const { getByRole, container, unmount } = renderTracking()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

    // Continue (suggest-time off) → a new row inheriting the relations but with
    // blank times; the description editor auto-opens. Close it and fill the times:
    // Enter on start guides to the still-missing end; Enter on end completes the
    // row and auto-saves it.
    fireEvent.click(getByRole('button', { name: 'Continue' }))
    await waitFor(() => expect(container.querySelector('tbody td[data-col-key="description"] input')).toBeInTheDocument())
    fireEvent.keyDown(container.querySelector('tbody td[data-col-key="description"] input')!, { key: 'Escape' })

    const startInput = editCell(container, 'start')
    fireEvent.input(startInput, { target: { value: '09:00' } })
    fireEvent.keyDown(startInput, { key: 'Enter' })
    const endInput = await waitFor(() => {
      const el = container.querySelector<HTMLInputElement>('tbody td[data-col-key="end"] input')
      if (el === null) throw new Error('end editor not open (guided flow)')

      return el
    })
    fireEvent.input(endInput, { target: { value: '09:30' } })
    fireEvent.keyDown(endInput, { key: 'Enter' })

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ start: '09:00', end: '09:30' })))
    // The edit session survives the re-key: the description editor is open on the
    // PERSISTED row (id 77), focused, seeded with the saved description — the user
    // can type on immediately. The temp new-row is gone.
    const resumed = await waitFor(() => {
      const el = container.querySelector<HTMLInputElement>('td[data-row-id="77"][data-col-key="description"] input')
      if (el === null) throw new Error('description editor not resumed on the persisted row')

      return el
    })
    expect(resumed.value).toBe('Work')
    expect(document.activeElement).toBe(resumed)
    expect(container.querySelector('tr.tracking-row.is-new')).toBeNull()

    unmount()
  })

  it('the resume survives when the Enter-save finds an earlier flush still in flight (#588)', async () => {
    // The CI-observed ordering: an earlier flush of the new row (here: a blur
    // commit; on CI a row-leave flush the server rejected) is STILL IN FLIGHT
    // when Enter commits the row — the Enter-flush bails on the savingRows
    // guard, and the save that finally persists the row runs from the follow-up
    // refreshHints. The resume intent must stick to the ROW, not to the
    // swallowed call.
    window.APP_CONFIG!.suggestTime = true
    window.APP_CONFIG!.minEntryDuration = 15
    try {
      const entriesList: unknown[] = [{ entry: { ...DEFAULT_ENTRY, date: todayDmy(), end: '10:30', class: 0 } }]
      mockTracking({
        entries: entriesList,
        customers: [{ customer: { id: 1, name: 'ACME' } }],
        projects: [{ project: { id: 4, name: 'Site' } }],
        activities: [{ activity: { id: 5, name: 'Dev' } }],
      })
      const saved = {
        id: 77, date: todayDmy(), start: '10:30', end: '12:00', user: 3, customer: 1, project: 4,
        activity: 5, duration: '1:30', durationMinutes: 90, class: 0, ticket: 'ABC-1', description: 'Work more x',
      }
      // First POST: the in-flight flush — rejected only AFTER the Enter commit
      // below. Later POSTs: persist the row and land it in the refetch.
      let rejectFirst: ((reason: Error) => void) | undefined
      postJson.mockImplementationOnce(() => new Promise((_resolve, reject) => { rejectFirst = reject }))
      postJson.mockImplementation(() => {
        entriesList.push({ entry: { ...saved, worklog: null, extTicket: null } })

        return Promise.resolve({ result: saved })
      })
      const { getByRole, container, unmount } = renderTracking()
      await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

      // Continue → a complete pre-filled row; edit the description, then leave
      // the row: the blur commit auto-saves (POST #1, held pending).
      fireEvent.click(getByRole('button', { name: 'Continue' }))
      const descInput = await waitFor(() => {
        const el = container.querySelector<HTMLInputElement>('tbody td[data-col-key="description"] input')
        if (el === null) throw new Error('description editor not open on the Continue row')

        return el
      })
      fireEvent.input(descInput, { target: { value: 'Work more' } })
      container.querySelector<HTMLElement>('td[data-row-id="1"][data-col-key="description"]')!.focus()
      await waitFor(() => expect(postJson).toHaveBeenCalledTimes(1))

      // Back on the new row: commit another edit with Enter while POST #1 is
      // still in flight — this flush is swallowed by the savingRows guard.
      const descAgain = editCell(container, 'description')
      fireEvent.input(descAgain, { target: { value: 'Work more x' } })
      fireEvent.keyDown(descAgain, { key: 'Enter' })

      // Now the in-flight flush fails — the follow-up flush must persist the
      // row AND still resume the edit session in description.
      rejectFirst!(new Error('Unprocessable entity'))

      const resumed = await waitFor(() => {
        const el = container.querySelector<HTMLInputElement>('td[data-row-id="77"][data-col-key="description"] input')
        if (el === null) throw new Error('description editor not resumed on the persisted row')

        return el
      })
      expect(resumed.value).toBe('Work more x')
      expect(document.activeElement).toBe(resumed)

      unmount()
    } finally {
      window.APP_CONFIG!.suggestTime = false
      window.APP_CONFIG!.minEntryDuration = 5
    }
  })

  it('a row-leave save of a new row does not steal focus back into an editor (#588)', async () => {
    window.APP_CONFIG!.suggestTime = true
    window.APP_CONFIG!.minEntryDuration = 15
    try {
      const entriesList: unknown[] = [{ entry: { ...DEFAULT_ENTRY, date: todayDmy(), end: '10:30', class: 0 } }]
      mockTracking({
        entries: entriesList,
        customers: [{ customer: { id: 1, name: 'ACME' } }],
        projects: [{ project: { id: 4, name: 'Site' } }],
        activities: [{ activity: { id: 5, name: 'Dev' } }],
      })
      mockRekeyedSave(entriesList, {
        id: 78, date: todayDmy(), start: '10:30', end: '12:00', user: 3, customer: 1, project: 4,
        activity: 5, duration: '1:30', durationMinutes: 90, class: 0, ticket: 'ABC-1', description: 'Work',
      })
      const { getByRole, container, unmount } = renderTracking()
      await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

      // Continue → a complete pre-filled row (suggest-time). Tab out of the auto-
      // opened description editor commits in-row (deferred save), then moving to
      // ANOTHER row saves the new row on row-leave.
      fireEvent.click(getByRole('button', { name: 'Continue' }))
      const descInput = await waitFor(() => {
        const el = container.querySelector<HTMLInputElement>('tbody td[data-col-key="description"] input')
        if (el === null) throw new Error('description editor not open on the Continue row')

        return el
      })
      fireEvent.keyDown(descInput, { key: 'Tab' })

      const otherCell = container.querySelector<HTMLElement>('td[data-row-id="1"][data-col-key="description"]')!
      otherCell.focus()

      await waitFor(() => expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ start: '10:30', end: '12:00' })))
      // The user had left the row — the save must NOT reopen an editor or move focus.
      await waitFor(() => expect(container.querySelector('tr.tracking-row.is-new')).toBeNull())
      expect(document.querySelector('input.inline-editor')).toBeNull()
      expect(document.activeElement).toBe(otherCell)

      unmount()
    } finally {
      window.APP_CONFIG!.suggestTime = false
      window.APP_CONFIG!.minEntryDuration = 5
    }
  })

  it('a failed Enter-save leaves no stale resume intent for a later row-leave flush (#588)', async () => {
    // The Enter-save itself fails; the user gives up and clicks a cell in a
    // DIFFERENT row. The row-leave flush retries and persists the row — the
    // success must not reopen an editor or yank focus (unlike the in-flight
    // case above, where the intent came from a swallowed flush and the retry
    // legitimately resumes). Pins the end-to-end invariant: in jsdom the rekey
    // remount disposes the roving handle before the resume could fire, so this
    // cannot discriminate the intent-cleanup in flushRow's catch specifically —
    // that cleanup is belt-and-braces for timings where the handle survives.
    window.APP_CONFIG!.suggestTime = true
    window.APP_CONFIG!.minEntryDuration = 15
    try {
      const entriesList: unknown[] = [{ entry: { ...DEFAULT_ENTRY, date: todayDmy(), end: '10:30', class: 0 } }]
      mockTracking({
        entries: entriesList,
        customers: [{ customer: { id: 1, name: 'ACME' } }],
        projects: [{ project: { id: 4, name: 'Site' } }],
        activities: [{ activity: { id: 5, name: 'Dev' } }],
      })
      mockRekeyedSave(entriesList, {
        id: 79, date: todayDmy(), start: '10:30', end: '12:00', user: 3, customer: 1, project: 4,
        activity: 5, duration: '1:30', durationMinutes: 90, class: 0, ticket: 'ABC-1', description: 'Work',
      })
      // The once-implementation is consumed before mockRekeyedSave's default:
      // the Enter-save POST rejects, every later POST persists + rekeys.
      postJson.mockImplementationOnce(() => Promise.reject(new Error('overlap')))
      const { getByRole, container, unmount } = renderTracking()
      await waitFor(() => expect(getByRole('gridcell', { name: 'ABC-1' })).toBeInTheDocument())

      fireEvent.click(getByRole('button', { name: 'Continue' }))
      const descInput = await waitFor(() => {
        const el = container.querySelector<HTMLInputElement>('tbody td[data-col-key="description"] input')
        if (el === null) throw new Error('description editor not open on the Continue row')

        return el
      })
      fireEvent.input(descInput, { target: { value: 'Work' } })
      fireEvent.keyDown(descInput, { key: 'Enter' })
      // The rejection settles within the microtasks before waitFor's next poll
      // tick, so observing the call implies the catch (intent cleanup) ran.
      await waitFor(() => expect(postJson).toHaveBeenCalledTimes(1))
      await waitFor(() => expect(container.querySelector('tr.tracking-row.is-new')).not.toBeNull())

      // Give up: focus a cell in another row → row-leave flush retries, succeeds.
      const otherCell = container.querySelector<HTMLElement>('td[data-row-id="1"][data-col-key="description"]')!
      otherCell.focus()
      await waitFor(() => expect(postJson).toHaveBeenCalledTimes(2))
      await waitFor(() => expect(container.querySelector('tr.tracking-row.is-new')).toBeNull())

      // The stale intent must NOT fire: no editor reopens, focus stays put.
      expect(document.querySelector('input.inline-editor')).toBeNull()
      expect(document.activeElement).toBe(otherCell)

      unmount()
    } finally {
      window.APP_CONFIG!.suggestTime = false
      window.APP_CONFIG!.minEntryDuration = 5
    }
  })

  it('gates the ticket link behind Ctrl/Cmd — a plain click is prevented (starts editing)', async () => {
    mockTracking({
      entries: [{ entry: { ...DEFAULT_ENTRY, id: 1, date: '16/06/2026', ticket: 'ABC-1', customer: 1, project: 4 } }],
      projects: [{ project: { id: 4, name: 'Site', customer: 1, ticket_system: 2 } }],
      ticketSystems: [{ ticketSystem: { id: 2, name: 'Jira', ticketUrl: 'https://jira/browse/%s' } }],
    })
    const { container, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('a.ticket-link')).toBeInTheDocument())
    const link = container.querySelector('a.ticket-link') as HTMLAnchorElement

    // Plain click: navigation prevented — the click bubbles to the cell and
    // starts inline editing instead of opening the ticket system.
    const plain = new MouseEvent('click', { bubbles: true, cancelable: true })
    link.dispatchEvent(plain)
    expect(plain.defaultPrevented).toBe(true)

    // Ctrl+click (the activation key): the link keeps its default behaviour.
    const modified = new MouseEvent('click', { bubbles: true, cancelable: true, ctrlKey: true })
    link.dispatchEvent(modified)
    expect(modified.defaultPrevented).toBe(false)

    unmount()
  })

  it('offers every row action in the kebab menu and fires the chosen one', async () => {
    mockTracking({
      entries: [{ entry: { ...DEFAULT_ENTRY, id: 1, date: '16/06/2026', ticket: 'ABC-1', customer: 1, project: 4 } }],
    })
    const { container, getByRole, getAllByRole, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('.action-menu')).toBeInTheDocument())

    // Open via click (touch/keyboard path; hover is a pointer-only accelerator).
    fireEvent.click(getByRole('button', { name: 'Row actions' }))
    const menu = await waitFor(() => {
      const pop = container.querySelector('.action-menu-pop')
      expect(pop).toBeInTheDocument()

      return pop as HTMLElement
    })
    // Saved latest row: Info keeps its slot before the optional Prolong action.
    expect(Array.from(menu.querySelectorAll("[role='menuitem']")).map((item) => item.textContent?.trim()))
      .toEqual(['Continue', 'Info', 'Prolong', 'Delete'])

    // Choosing Continue clones the row (same effect as the icon button) and closes the menu.
    // The popup starts visibility:hidden and is revealed on the next frame once positioned,
    // so wait for the item to be accessible (getByRole ignores visibility:hidden nodes).
    fireEvent.click(await waitFor(() => getByRole('menuitem', { name: /Continue/ })))
    await waitFor(() => expect(getAllByRole('row').length).toBeGreaterThan(2))
    expect(container.querySelector('.action-menu-pop')).not.toBeInTheDocument()

    unmount()
  })

  it('closes the kebab menu with Escape', async () => {
    mockTracking({
      entries: [{ entry: { ...DEFAULT_ENTRY, id: 1, date: '16/06/2026', ticket: 'ABC-1', customer: 1, project: 4 } }],
    })
    const { container, getByRole, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('.action-menu')).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Row actions' }))
    await waitFor(() => expect(container.querySelector('.action-menu-pop')).toBeInTheDocument())

    fireEvent.keyDown(container.querySelector('.action-menu-pop')!, { key: 'Escape' })
    await waitFor(() => expect(container.querySelector('.action-menu-pop')).not.toBeInTheDocument())

    unmount()
  })

  // One saved row with its kebab button focused, as a keyboard user reaches it.
  const renderWithFocusedKebab = async (extra: Omit<MockData, 'entries'> = {}): Promise<ReturnType<typeof renderTracking> & { kebab: HTMLElement }> => {
    mockTracking({
      ...extra,
      entries: [{ entry: { ...DEFAULT_ENTRY, id: 1, date: '16/06/2026', ticket: 'ABC-1', customer: 1, project: 4 } }],
    })
    const view = renderTracking()
    await waitFor(() => expect(view.container.querySelector('.action-menu')).toBeInTheDocument())
    const kebab = view.getByRole('button', { name: 'Row actions' })
    kebab.focus()

    return { ...view, kebab }
  }

  it('opens the kebab menu from the keyboard on its first item, moves with the arrow keys and returns the focus on Escape', async () => {
    const { container, unmount, kebab } = await renderWithFocusedKebab()

    // detail 0: the click a keyboard Enter/Space produces.
    fireEvent.click(kebab, { detail: 0 })
    await waitFor(() => expect(document.activeElement?.textContent?.trim()).toBe('Continue'))
    const key = (k: string): void => { fireEvent.keyDown(document.activeElement!, { key: k }) }
    key('ArrowDown')
    expect(document.activeElement?.textContent?.trim()).toBe('Info')
    key('End')
    expect(document.activeElement?.textContent?.trim()).toBe('Delete')
    key('ArrowDown')
    expect(document.activeElement?.textContent?.trim()).toBe('Continue')
    key('ArrowUp')
    expect(document.activeElement?.textContent?.trim()).toBe('Delete')
    key('Home')
    expect(document.activeElement?.textContent?.trim()).toBe('Continue')

    key('Escape')
    await waitFor(() => expect(container.querySelector('.action-menu-pop')).not.toBeInTheDocument())
    expect(document.activeElement).toBe(kebab)

    unmount()
  })

  it('leaves the focus on the kebab when a pointer opens the menu', async () => {
    const { getByRole, unmount, kebab } = await renderWithFocusedKebab()

    fireEvent.click(kebab, { detail: 1 })
    await waitFor(() => getByRole('menuitem', { name: /Continue/ }))
    expect(document.activeElement).toBe(kebab)

    unmount()
  })

  it('returns the focus to the kebab when the delete dialog opened from the menu is cancelled', async () => {
    const { getByRole, unmount, kebab } = await renderWithFocusedKebab()

    fireEvent.click(kebab, { detail: 0 })
    const del = await waitFor(() => getByRole('menuitem', { name: /Delete/ }))
    del.focus()
    fireEvent.click(del)
    const dialog = await waitFor(() => screen.getByRole('dialog', { name: 'Delete entry?' }))
    // A keyboard user presses Cancel with the focus on it (inside the dialog).
    const cancel = within(dialog).getByRole('button', { name: 'Cancel' })
    cancel.focus()
    fireEvent.click(cancel)

    await waitFor(() => expect(document.querySelector('[role="dialog"]')).not.toBeInTheDocument())
    await waitFor(() => expect(document.activeElement).toBe(kebab))

    unmount()
  })

  // Every way the menu closes unmounts its items. A focus inside them must go back
  // to the kebab, not fall to <body> (WCAG 2.4.3).
  const openMenuFromKeyboard = async (view: Awaited<ReturnType<typeof renderWithFocusedKebab>>, item: RegExp): Promise<HTMLElement> => {
    fireEvent.click(view.kebab, { detail: 0 })
    await waitFor(() => expect(document.activeElement?.textContent?.trim()).toBe('Continue'))
    const target = view.getByRole('menuitem', { name: item })
    target.focus()

    return target
  }

  it('returns the focus to the kebab when a scroll dismisses the menu it was in', async () => {
    const view = await renderWithFocusedKebab()
    await openMenuFromKeyboard(view, /Info/)

    fireEvent.scroll(window)

    await waitFor(() => expect(view.container.querySelector('.action-menu-pop')).not.toBeInTheDocument())
    expect(document.activeElement).toBe(view.kebab)
    view.unmount()
  })

  it('returns the focus to the kebab when the hover grace timer closes the menu it was in', async () => {
    const view = await renderWithFocusedKebab()
    await openMenuFromKeyboard(view, /Info/)
    const wrapper = view.container.querySelector('.action-menu')!

    vi.useFakeTimers()
    try {
      wrapper.dispatchEvent(Object.assign(new Event('pointerleave'), { pointerType: 'mouse' }))
      vi.advanceTimersByTime(200)
    } finally {
      vi.useRealTimers()
    }

    expect(view.container.querySelector('.action-menu-pop')).not.toBeInTheDocument()
    expect(document.activeElement).toBe(view.kebab)
    view.unmount()
  })

  // Two rows; the first row's kebab is opened from the keyboard (Enter: click with detail 0).
  const openFirstOfTwoRowMenusFromKeyboard = async () => {
    mockTracking({
      entries: [
        { entry: { ...DEFAULT_ENTRY, id: 1, date: '16/06/2026', ticket: 'ABC-1', customer: 1, project: 4 } },
        { entry: { ...DEFAULT_ENTRY, id: 2, date: '16/06/2026', start: '13:00', end: '14:00', ticket: 'ABC-2', customer: 1, project: 4 } },
      ],
    })
    const view = renderTracking()
    await waitFor(() => expect(view.container.querySelectorAll('.action-menu')).toHaveLength(2))
    const kebab = view.getAllByRole('button', { name: 'Row actions' })[0]!
    kebab.focus()
    fireEvent.click(kebab, { detail: 0 })
    const owner = kebab.closest('.action-menu')!
    const other = Array.from(view.container.querySelectorAll('.action-menu')).find((wrapper) => wrapper !== owner)!

    return { view, kebab, owner, other }
  }

  it('a keyboard-opened menu closed before its first frame does not hand the focus to a later hover-opened menu', async () => {
    const { view, kebab, other } = await openFirstOfTwoRowMenusFromKeyboard()
    // Dismissed by a scroll in the frame it was opened in.
    fireEvent.scroll(window)
    await new Promise((resolve) => requestAnimationFrame(() => resolve(undefined)))

    other.dispatchEvent(Object.assign(new Event('pointerenter'), { pointerType: 'mouse' }))

    await waitFor(() => expect(other.querySelector('.action-menu-pop')).not.toBeNull())
    await new Promise((resolve) => requestAnimationFrame(() => resolve(undefined)))
    expect(document.activeElement).toBe(kebab)
    view.unmount()
  })

  it("returns the focus to the kebab when the pointer drifts onto another row's menu", async () => {
    const { view, kebab, owner, other } = await openFirstOfTwoRowMenusFromKeyboard()
    await waitFor(() => expect(document.activeElement?.textContent?.trim()).toBe('Continue'))
    view.getByRole('menuitem', { name: /Info/ }).focus()

    // A resting mouse pointer the moved rows bring under it opens the other menu.
    other.dispatchEvent(Object.assign(new Event('pointerenter'), { pointerType: 'mouse' }))

    expect(owner.querySelector('.action-menu-pop')).toBeNull()
    expect(other.querySelector('.action-menu-pop')).not.toBeNull()
    expect(document.activeElement).toBe(kebab)
    view.unmount()
  })

  it('returns the focus to the kebab when the Info dialog opened from the menu closes', async () => {
    const scope = (name: string) => ({ scope: name, name, entries: 1, total: 60, own: 60, estimation: 0 })
    const view = await renderWithFocusedKebab({
      summary: { customer: scope('customer'), project: scope('project'), activity: scope('activity'), ticket: scope('ticket'), warnings: [] },
    })
    const info = await openMenuFromKeyboard(view, /Info/)
    fireEvent.click(info)

    const dialog = await waitFor(() => screen.getByRole('dialog', { name: 'Info' }))
    const close = within(dialog).getByRole('button', { name: 'Close' })
    close.focus()
    fireEvent.click(close)

    await waitFor(() => expect(document.querySelector('[role="dialog"]')).not.toBeInTheDocument())
    await waitFor(() => expect(document.activeElement).toBe(view.getByRole('button', { name: 'Row actions' })))
    view.unmount()
  })

  it('returns the focus to the row kebab after Prolong from the menu re-renders the row', async () => {
    postJson.mockResolvedValue({ result: { ...DEFAULT_ENTRY, id: 1, date: '2026-06-16', ticket: 'ABC-1', customer: 1, project: 4, end: '12:00', version: 6 } })
    const view = await renderWithFocusedKebab()
    const prolong = await openMenuFromKeyboard(view, /Prolong/)
    fireEvent.click(prolong)

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/tracking/save', expect.objectContaining({ id: 1 })))
    await waitFor(() => expect(document.activeElement).toBe(view.getByRole('button', { name: 'Row actions' })))
    view.unmount()
  })

  it('hands the focus to the new row after Continue from the menu, not back to the kebab', async () => {
    const view = await renderWithFocusedKebab()
    const cont = await openMenuFromKeyboard(view, /Continue/)
    fireEvent.click(cont)

    await waitFor(() => expect(document.activeElement?.closest('tr')).not.toBeNull())
    expect(document.activeElement?.closest('[aria-haspopup="menu"]')).toBeNull()
    expect(document.activeElement).not.toBe(document.body)
    view.unmount()
  })

  it('closes the kebab menu on scroll (the fixed popup must not strand from its button)', async () => {
    mockTracking({
      entries: [{ entry: { ...DEFAULT_ENTRY, id: 1, date: '16/06/2026', ticket: 'ABC-1', customer: 1, project: 4 } }],
    })
    const { container, getByRole, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('.action-menu')).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Row actions' }))
    await waitFor(() => expect(container.querySelector('.action-menu-pop')).toBeInTheDocument())

    // The popup is position:fixed; a scroll would leave it stranded away from its
    // button, so a captured scroll (table or page) dismisses it.
    fireEvent.scroll(window)
    await waitFor(() => expect(container.querySelector('.action-menu-pop')).not.toBeInTheDocument())

    unmount()
  })

  it('gives the kebab hover menu a close grace period (survives a brief pointer exit)', async () => {
    mockTracking({
      entries: [{ entry: { ...DEFAULT_ENTRY, id: 1, date: '16/06/2026', ticket: 'ABC-1', customer: 1, project: 4 } }],
    })
    const { container, unmount } = renderTracking()
    await waitFor(() => expect(container.querySelector('.action-menu')).toBeInTheDocument())
    const wrapper = container.querySelector('.action-menu')!

    // pointerenter/leave don't bubble and jsdom has no PointerEvent — dispatch
    // plain events carrying the pointerType the handlers check.
    const pointer = (type: string): Event => Object.assign(new Event(type), { pointerType: 'mouse' })

    // Hover opens (Solid signals apply synchronously).
    wrapper.dispatchEvent(pointer('pointerenter'))
    expect(container.querySelector('.action-menu-pop')).toBeInTheDocument()

    vi.useFakeTimers()
    try {
      // Leaving does NOT close immediately — the cursor may be crossing the
      // small gap between the button and the popup.
      wrapper.dispatchEvent(pointer('pointerleave'))
      expect(container.querySelector('.action-menu-pop')).toBeInTheDocument()
      vi.advanceTimersByTime(100)
      expect(container.querySelector('.action-menu-pop')).toBeInTheDocument()

      // Re-entering within the grace period cancels the pending close for good.
      wrapper.dispatchEvent(pointer('pointerenter'))
      vi.advanceTimersByTime(500)
      expect(container.querySelector('.action-menu-pop')).toBeInTheDocument()

      // Leaving for longer than the grace period closes it.
      wrapper.dispatchEvent(pointer('pointerleave'))
      vi.advanceTimersByTime(200)
      expect(container.querySelector('.action-menu-pop')).not.toBeInTheDocument()
    } finally {
      vi.useRealTimers()
    }

    unmount()
  })
})

// #1073: /getTicketSystems is ROLE_ADMIN. A developer's work log must not
// request it: a remembered session gets a 302 to /login for it, which raises
// the re-login overlay over the page.
describe('Tracking for a non-admin (#1073)', () => {
  const adminRoles = window.APP_CONFIG!.roles

  afterEach(() => {
    window.APP_CONFIG!.roles = adminRoles
  })

  it('loads the work log without requesting the ROLE_ADMIN ticket systems', async () => {
    window.APP_CONFIG!.roles = ['ROLE_USER']
    mockApi()
    const { getByRole, unmount } = renderTracking()

    await waitFor(() => expect(getByRole('gridcell', { name: 'Work' })).toBeInTheDocument())
    expect(getJson.mock.calls.map((call) => call[0])).not.toContain('/getTicketSystems')

    unmount()
  })
})

// One human entry with several agent entries (ADR-031): every agent entry names the
// human one, the human entry names only its first agent entry.
describe('Tracking with several agent entries of one human entry (ADR-031)', () => {
  const HUMAN = {
    ...DEFAULT_ENTRY, id: 1, start: '09:00', end: '09:20', duration: '00:20', durationMinutes: 20,
    description: 'Work', source: 'human', estimated: true, version: 1, pairedEntry: 2,
  }
  const agentEntry = (id: number, start: string, end: string, minutes: number, description: string, pairedEntry = 1) => ({
    ...HUMAN, id, start, end, durationMinutes: minutes, description, source: 'agent', estimated: false, pairedEntry,
    duration: `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`,
  })
  const FIRST = agentEntry(2, '09:00', '10:30', 90, 'First session')
  const SECOND = agentEntry(3, '09:10', '09:40', 30, 'Second session')
  const THIRD = agentEntry(4, '09:50', '10:50', 60, 'Third session')
  const OTHER = { ...DEFAULT_ENTRY, id: 9, start: '12:00', end: '12:45', duration: '00:45', durationMinutes: 45, source: 'human', estimated: false }

  function renderEntries(entries: object[], view: 'grouped' | 'flat' = 'grouped') {
    localStorage.setItem('tt-worklog-view', view)
    mockApiWith(entries.map((entry) => ({ entry })))

    return renderTracking()
  }

  const entryRow = (container: HTMLElement, id: number): HTMLElement => {
    const row = container.querySelector<HTMLElement>(`tr.tracking-row:has(> td[data-row-id="${id}"])`)
    if (row === null) {
      throw new Error(`no row for entry ${id}`)
    }

    return row
  }
  const cell = (container: HTMLElement, id: number, colKey: string): HTMLElement =>
    entryRow(container, id).querySelector<HTMLElement>(`td[data-col-key="${colKey}"]`)!
  const shownIds = (container: HTMLElement): (string | null)[] =>
    [...container.querySelectorAll('tr.tracking-row')].map((row) => row.querySelector('td')!.getAttribute('data-row-id'))
  const toggleOf = (container: HTMLElement, id: number): HTMLButtonElement =>
    within(cell(container, id, 'duration')).getByRole('button')
  const barWidths = (container: HTMLElement, id: number): string[] =>
    [...cell(container, id, 'duration').querySelectorAll<HTMLElement>('.duration-bar')].map((bar) => bar.style.getPropertyValue('--duration-width'))
  const loaded = (container: HTMLElement): Promise<void> =>
    waitFor(() => expect(container.querySelector('tr.tracking-row')).not.toBeNull())

  async function openDeleteDialog(container: HTMLElement, id: number): Promise<HTMLElement> {
    fireEvent.click(within(entryRow(container, id)).getByRole('button', { name: 'Delete' }))

    return screen.findByRole('dialog')
  }

  it('keeps the markup of a pair with one agent entry', async () => {
    const { container, unmount } = renderEntries([HUMAN, agentEntry(2, '09:00', '11:30', 150, 'First session')])
    await loaded(container)

    expect(shownIds(container)).toEqual(['1'])
    expect(cell(container, 1, 'duration').outerHTML).toBe(
      '<td class="numeric" data-row-id="1" data-col-key="duration" role="gridcell" aria-colindex="4" tabindex="-1"><span class="worklog-duration"><span class="worklog-duration-line"><span class="duration-bar" aria-hidden="true" style="--duration-width: 20px;"></span><span class="num worklog-duration-value"><span class="duration-estimated" title="Estimated — please check">≈ </span>00:20</span></span><span class="worklog-duration-line is-agent-line"><span class="duration-bar is-agent" aria-hidden="true" style="--duration-width: 150px;"></span><span class="num worklog-duration-agent">Agent 02:30</span></span></span></td>',
    )
    expect(container.querySelector('.worklog-sessions-row')).toBeNull()

    unmount()
  })

  it.each([
    ['two', 'time', [FIRST, SECOND], '2 agent sessions', 'Agent 02:00'],
    ['three', 'time', [FIRST, SECOND, THIRD], '3 agent sessions', 'Agent 03:00'],
    ['three', 'context', [FIRST, SECOND, THIRD], '3 agent sessions', 'Agent 03:00'],
  ])('shows a human entry with %s agent entries as one row with their sum (%s order)', async (_count, sort, sessions, label, sum) => {
    localStorage.setItem('tt-worklog-sort', sort)
    const { container, unmount } = renderEntries([HUMAN, ...sessions, OTHER])
    await loaded(container)

    // No agent entry stands beside its human entry.
    expect(shownIds(container)).toEqual(['9', '1'])
    const duration = cell(container, 1, 'duration')
    expect(duration.querySelector('.worklog-duration-agent')?.textContent).toBe(sum)
    // The human figure stays its own.
    expect(duration.querySelector('.worklog-duration-value')?.textContent).toBe('≈ 00:20')
    expect(within(duration).getByRole('button', { name: `${sum} ${label}` })).toBeInTheDocument()
    expect(toggleOf(container, 1)).toHaveAttribute('aria-expanded', 'false')

    unmount()
  })

  it('adds the agent entries to the agent total of the day only', async () => {
    const { container, unmount } = renderEntries([HUMAN, FIRST, SECOND, THIRD, OTHER])
    await loaded(container)

    expect(container.querySelector('.worklog-total-human')?.textContent).toBe('Human 1:05')
    expect(container.querySelector('.worklog-total-agent')?.textContent).toBe('Agent 3:00')

    unmount()
  })

  it('scales the duration bars against the sum of the agent entries', async () => {
    const { container, unmount } = renderEntries([HUMAN, FIRST, SECOND, THIRD, OTHER])
    await loaded(container)

    // 180 agent minutes fill the track of 150 px: 20 and 45 minutes are read against them.
    expect(barWidths(container, 1)).toEqual(['17px', '150px'])
    expect(barWidths(container, 9)).toEqual(['38px'])

    unmount()
  })

  it('leaves agent entries whose human entry is not loaded on rows of their own', async () => {
    const { container, unmount } = renderEntries([
      OTHER,
      agentEntry(2, '09:00', '10:30', 90, 'First session', 77),
      agentEntry(3, '09:10', '09:40', 30, 'Second session', 77),
    ])
    await loaded(container)

    expect(shownIds(container)).toEqual(['9', '3', '2'])
    expect(within(cell(container, 2, 'duration')).queryByRole('button')).toBeNull()

    unmount()
  })

  it('keeps every entry on its own row in the flat view', async () => {
    const { container, unmount } = renderEntries([HUMAN, FIRST, SECOND, THIRD], 'flat')
    await loaded(container)

    expect(shownIds(container).sort()).toEqual(['1', '2', '3', '4'])
    expect(cell(container, 1, 'duration').textContent).toBe('00:20')
    fireEvent.click(within(entryRow(container, 1)).getByRole('button', { name: 'Row actions' }))
    expect((await screen.findAllByRole('menuitem')).map((item) => item.textContent?.trim())).not.toContain('Show agent sessions')

    // A list opened in the grouped view does not follow into the flat one.
    fireEvent.click(screen.getByRole('radio', { name: 'Grouped' }))
    expect(toggleOf(container, 1)).toHaveAttribute('tabindex', '-1')
    fireEvent.click(toggleOf(container, 1))
    expect(container.querySelector('.worklog-sessions-row')).not.toBeNull()
    fireEvent.click(screen.getByRole('radio', { name: 'Flat' }))
    expect(shownIds(container).sort()).toEqual(['1', '2', '3', '4'])
    expect(container.querySelector('.worklog-sessions-row')).toBeNull()

    unmount()
  })

  it('lists the sessions with time, duration and text, earliest first', async () => {
    const moved = { ...agentEntry(5, '08:00', '08:10', 10, 'Moved to another day'), date: '15/06/2026' }
    const { container, unmount } = renderEntries([HUMAN, THIRD, SECOND, FIRST, moved])
    await loaded(container)
    fireEvent.click(toggleOf(container, 1))

    const list = screen.getByRole('list', { name: 'Agent sessions of the entry 09:00–09:20' })
    expect(within(list).getAllByRole('listitem').map((item) => item.textContent)).toEqual([
      '2026-06-15 08:00–08:10 Duration: 00:10 Moved to another day',
      '09:00–10:30 Duration: 01:30 First session',
      '09:10–09:40 Duration: 00:30 Second session',
      '09:50–10:50 Duration: 01:00 Third session',
    ])
    // Read-only: nothing in the list takes the focus or opens an editor.
    expect(list.querySelector('button, a, input, [tabindex]')).toBeNull()
    expect(await axe(container)).toHaveNoViolations()

    fireEvent.click(toggleOf(container, 1))
    expect(screen.queryByRole('list', { name: /Agent sessions/ })).toBeNull()

    unmount()
  })

  it('reaches the sessions from the keyboard without a second tab stop in the grid', async () => {
    const { container, unmount } = renderEntries([HUMAN, FIRST, SECOND, { ...OTHER, start: '07:00', end: '07:45' }])
    await loaded(container)
    const tabStops = (): number => container.querySelectorAll('table [tabindex="0"], table button:not([tabindex])').length
    expect(tabStops()).toBe(1)
    const rowIndexes = (): (string | null)[] => [...container.querySelectorAll('tbody tr')].map((row) => row.getAttribute('aria-rowindex'))
    expect(rowIndexes()).toEqual(['2', '3', '4'])
    const intoView = vi.spyOn(HTMLElement.prototype, 'scrollIntoView')

    const duration = cell(container, 1, 'duration')
    duration.focus()
    fireEvent.keyDown(duration, { key: 'Enter' })
    const toggle = toggleOf(container, 1)
    expect(document.activeElement).toBe(toggle)

    fireEvent.click(toggle)
    expect(toggle).toHaveAttribute('aria-expanded', 'true')
    expect(document.activeElement).toBe(toggle)
    // The list is tied to the button, for a reader that stays in the grid.
    const list = screen.getByRole('list', { name: /Agent sessions/ })
    expect(toggle).toHaveAttribute('aria-controls', list.id)
    expect(intoView.mock.contexts).toContain(list)
    // Heading, entry, its list, next entry: the row that appeared is counted.
    expect(rowIndexes()).toEqual(['2', '3', '4', '5'])
    expect(toggle).toHaveAccessibleDescription('09:00–10:30 Duration: 01:30 First session 09:10–09:40 Duration: 00:30 Second session')
    expect(tabStops()).toBe(1)

    fireEvent.keyDown(toggle, { key: 'Escape' })
    expect(document.activeElement).toBe(duration)
    // The arrow keys step over the list and keep the column.
    fireEvent.keyDown(duration, { key: 'ArrowDown' })
    expect(document.activeElement).toBe(cell(container, 9, 'duration'))

    unmount()
  })

  it.each([
    ['view', 'Flat', 'Grouped'],
    ['order', 'Customer · project', 'Time'],
  ])('keeps the one tab stop when the %s changes', async (_what, there, back) => {
    const { container, unmount } = renderEntries([HUMAN, FIRST, SECOND])
    await loaded(container)

    for (const name of [there, back]) {
      fireEvent.click(screen.getByRole('radio', { name }))
      expect(container.querySelectorAll('table [tabindex="0"], table button:not([tabindex])')).toHaveLength(1)
      expect(cell(container, 1, 'duration')).toHaveAttribute('role', 'gridcell')
    }

    unmount()
  })

  it('keeps an open list open across a refetch', async () => {
    const { container, unmount } = renderEntries([HUMAN, FIRST, SECOND])
    await loaded(container)
    fireEvent.click(toggleOf(container, 1))
    mockApiWith([HUMAN, FIRST, SECOND, THIRD].map((entry) => ({ entry })))
    fireEvent.click(screen.getByRole('button', { name: 'Refresh' }))

    await waitFor(() => expect(within(screen.getByRole('list', { name: /Agent sessions/ })).getAllByRole('listitem')).toHaveLength(3))

    unmount()
  })

  it('offers the sessions in the row menu, which stays when the duration column is hidden', async () => {
    const { container, unmount } = renderEntries([HUMAN, FIRST, SECOND, OTHER])
    await loaded(container)
    const menuItems = async (id: number): Promise<(string | undefined)[]> => {
      fireEvent.click(within(entryRow(container, id)).getByRole('button', { name: 'Row actions' }))

      return (await screen.findAllByRole('menuitem')).map((item) => item.textContent?.trim())
    }

    expect(await menuItems(9)).toEqual(['Continue', 'Info', 'Prolong', 'Delete'])
    expect(await menuItems(1)).toEqual(['Continue', 'Info', 'Show agent sessions', 'Delete'])
    fireEvent.click(screen.getByRole('menuitem', { name: 'Show agent sessions' }))
    expect(screen.getByRole('list', { name: /Agent sessions/ })).toBeInTheDocument()
    expect(await menuItems(1)).toContain('Hide agent sessions')
    fireEvent.click(screen.getByRole('menuitem', { name: 'Hide agent sessions' }))
    expect(screen.queryByRole('list', { name: /Agent sessions/ })).toBeNull()

    unmount()
  })

  it('hands the closing line of the row to an open list', async () => {
    const { container, unmount } = renderEntries([HUMAN, FIRST, SECOND])
    await loaded(container)
    expect(entryRow(container, 1)).toHaveClass('is-daybreak', 'is-block-end')
    expect(entryRow(container, 1)).not.toHaveClass('has-open-sessions')

    fireEvent.click(toggleOf(container, 1))
    expect(entryRow(container, 1)).toHaveClass('has-open-sessions')
    expect(container.querySelector('.worklog-sessions-row')).toHaveClass('is-daybreak', 'is-block-end')

    unmount()
  })

  it.each([
    ['a human entry with its sessions', 1, [HUMAN, FIRST, SECOND, THIRD], 'This permanently deletes the selected entry and all its agent sessions.'],
    ['a human entry of the rule whose sessions are out of range', 1, [{ ...HUMAN, ruleOwned: true }], 'This permanently deletes the selected entry and all its agent sessions.'],
    ['an agent entry whose human entry is out of range', 2, [FIRST], 'This permanently deletes this agent session. Its human entry can go too, if no other session belongs to it.'],
    ['one session of several', 3, [HUMAN, FIRST, SECOND, THIRD], 'This permanently deletes only this agent session. The human time is then calculated again, if the booking rule may still change that entry.'],
    ['one session of several without their human entry', 3, [FIRST, SECOND], 'This permanently deletes only this agent session. The human time is then calculated again, if the booking rule may still change that entry.'],
    ['a human entry with one agent entry', 1, [HUMAN, FIRST], 'The selected entry belongs to a human/agent pair. This permanently deletes both entries.'],
    ['the agent entry of a pair', 2, [HUMAN, FIRST], 'The selected entry belongs to a human/agent pair. This permanently deletes both entries.'],
    ['the agent entry of a human entry of the rule, which can have sessions out of range', 2, [{ ...HUMAN, ruleOwned: true }, FIRST], 'This permanently deletes this agent session. Its human entry can go too, if no other session belongs to it.'],
    ['the agent entry of a human entry that somebody changed', 2, [{ ...HUMAN, ruleOwned: false }, FIRST], 'This permanently deletes only this agent session. The human time is then calculated again, if the booking rule may still change that entry.'],
    ['a human entry that somebody changed', 1, [{ ...HUMAN, ruleOwned: false }, FIRST], 'This permanently deletes the selected entry and all its agent sessions.'],
  ])('says what the deletion of %s removes', async (_case, id, entries, text) => {
    const { container, unmount } = renderEntries(entries, 'flat')
    await loaded(container)

    expect((await openDeleteDialog(container, id)).querySelector('.dialog-body')?.textContent).toBe(text)

    unmount()
  })

  // The list keeps every row after the deletion, so a draft that is left shows.
  it.each([
    ['the entry and all its sessions', 1, [1, 2, 3], []],
    ['one session', 3, [3], [1, 2]],
  ])('drops the drafts of the rows the server removed: %s', async (_case, id, deleted, kept) => {
    const { container, unmount } = renderEntries([HUMAN, FIRST, SECOND], 'flat')
    await loaded(container)
    // A start that is no time makes the entry incomplete: the draft stays unsaved.
    for (const rowId of [1, 2, 3]) {
      const start = cell(container, rowId, 'start')
      start.focus()
      fireEvent.keyDown(start, { key: 'Enter' })
      fireEvent.input(start.querySelector('input')!, { target: { value: 'x' } })
      fireEvent.keyDown(start.querySelector('input')!, { key: 'Enter' })
    }
    const drafted = (): number[] => [1, 2, 3].filter((rowId) => cell(container, rowId, 'start').textContent === 'x')
    await waitFor(() => expect(drafted()).toEqual([1, 2, 3]))

    postForm.mockResolvedValue(JSON.stringify({ success: true, deleted, recalculated: null }))
    fireEvent.click(within(await openDeleteDialog(container, id)).getByRole('button', { name: 'Delete' }))

    await waitFor(() => expect(postForm).toHaveBeenCalledWith('/tracking/delete', { id }))
    await waitFor(() => expect(drafted()).toEqual(kept))

    unmount()
  })

  it('shows the human time the server calculated after one session is gone', async () => {
    const { container, unmount } = renderEntries([HUMAN, FIRST, SECOND, THIRD], 'flat')
    await loaded(container)
    postForm.mockImplementation(() => {
      mockApiWith([{ ...HUMAN, end: '09:12', duration: '00:12', durationMinutes: 12, version: 2 }, SECOND, THIRD].map((entry) => ({ entry })))

      return Promise.resolve(JSON.stringify({ success: true, deleted: [2], recalculated: { id: 1, human_minutes: 12 } }))
    })
    fireEvent.click(within(await openDeleteDialog(container, 2)).getByRole('button', { name: 'Delete' }))

    await waitFor(() => expect(cell(container, 1, 'duration').textContent).toBe('00:12'))
    expect(shownIds(container).sort()).toEqual(['1', '3', '4'])

    unmount()
  })

  it.each([
    ['en', 2, '2 agent sessions'],
    ['de', 2, '2 Agenten-Sitzungen'],
    ['es', 2, '2 sesiones de agente'],
    ['fr', 2, '2 sessions d’agent'],
    ['ru', 3, '3 сессии агента'],
    ['ru', 5, '5 сессий агента'],
    ['ru', 21, '21 сессия агента'],
  ] as const)('counts the sessions in %s: %i', (locale, count, text) => {
    expect(m.worklog_agent_sessions({ count }, { locale })).toBe(text)
  })

  it.each([
    ['en', 'This permanently deletes the selected entry and all its agent sessions.'],
    ['de', 'Der ausgewählte Eintrag und alle zugehörigen Agenten-Sitzungen werden endgültig gelöscht.'],
    ['es', 'Esto elimina definitivamente la entrada seleccionada y todas sus sesiones de agente.'],
    ['fr', 'Cette action supprime définitivement la saisie sélectionnée et toutes ses sessions d’agent.'],
    ['ru', 'Выбранная запись и все связанные с ней сессии агента будут удалены безвозвратно.'],
  ] as const)('names the sessions a deletion takes along in %s', (locale, text) => {
    expect(m.tracking_delete_body_unit({}, { locale })).toBe(text)
  })
})
