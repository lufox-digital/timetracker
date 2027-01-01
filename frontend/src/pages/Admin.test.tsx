/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { cleanup, fireEvent, isInaccessible, screen, waitFor, within } from '@solidjs/testing-library'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { expectBusyButtonKeepsFocus, never } from '../test/busyButton'
import { axe } from 'vitest-axe'

import { ApiError } from '../api/client'
import { adminEntities } from '../admin/entities'
import type { EntityDescriptor, FieldDef } from '../admin/types'
import { AdminCrudShell } from '../components/AdminCrudShell'
import { dismissGridLeaveNotices, gridLeaveNotices } from '../lib/gridLeaveNotice'
import { renderWithProviders } from '../test/renderWithProviders'
import { m } from '../paraglide/messages.js'
import Admin, { adminSectionTitle } from './Admin'

const getJson = vi.fn()
const postJson = vi.fn()
const postMultipart = vi.fn()

vi.mock('../api/client', () => {
  class MockApiError extends Error {
    constructor(public status: number, message: string) {
      super(message)
      this.name = 'ApiError'
    }
  }

  return {
    SessionExpiredError: class extends Error {},
    ApiError: MockApiError,
    apiErrorMessage: (error: unknown, fallback: string) => (error instanceof MockApiError ? error.message : fallback),
    getJson: (...args: unknown[]) => getJson(...args),
    postJson: (...args: unknown[]) => postJson(...args),
    postMultipart: (...args: unknown[]) => postMultipart(...args),
  }
})

function mockEndpoints() {
  getJson.mockImplementation((path: string) => {
    switch (path) {
      case '/getAllCustomers':
        return Promise.resolve([{ customer: { id: 1, name: 'ACME', active: true, global: false, teams: [2] } }])
      case '/getAllTeams':
        return Promise.resolve([{ team: { id: 2, name: 'Backend', lead_user_id: 3 } }])
      case '/getAllUsers':
        return Promise.resolve([{ user: { id: 3, username: 'jdoe', abbr: 'JD', type: 'DEV', active: true, teams: [2] } }])
      case '/getAllProjects':
        return Promise.resolve([{ project: { id: 4, name: 'Site', customer: 1, jiraId: 'ABC', active: true, global: false } }])
      case '/getActivities':
        return Promise.resolve([{ activity: { id: 5, name: 'Dev', needsTicket: false, factor: 1 } }])
      case '/getAllHolidays':
        return Promise.resolve([{ holiday: { id: 1, day: '2026-01-01', name: 'New Year' } }])
      case '/getTicketSystems':
        return Promise.resolve([{ ticketSystem: { id: 6, name: 'Jira', type: 'JIRA', bookTime: true, url: 'https://x' } }])
      default:
        return Promise.resolve([])
    }
  })
}

function renderAdmin(path = '/admin') {
  return renderWithProviders(undefined, {
    route: { initialPath: path, path: '/admin/:entity?', component: Admin },
  })
}

// Lists one holiday (New Year, 2026-01-01). The first save — the day move — hangs
// until the returned resolveMove() runs; the server has then moved the holiday,
// so the refetch lists it under 2026-01-02 (or, with refetchFails, the list
// request fails from then on). Later saves resolve as the renamed row.
function mockHolidayMoveInFlight(refetchFails = false): () => void {
  let holidays = [{ holiday: { id: 1, day: '2026-01-01', name: 'New Year', version: 1 } }]
  mockEndpoints()
  const listed = getJson.getMockImplementation() as (path: string) => Promise<unknown>
  getJson.mockImplementation((path: string) => (path === '/getAllHolidays' ? Promise.resolve(holidays) : listed(path)))
  let resolveMove!: () => void
  postJson
    .mockImplementationOnce(() => new Promise((resolve) => {
      resolveMove = () => {
        // The server moved the holiday: the refetch lists it, under its id, on its new day.
        holidays = [{ holiday: { id: 1, day: '2026-01-02', name: 'New Year', version: 2 } }]
        if (refetchFails) {
          getJson.mockImplementation((path: string) =>
            (path === '/getAllHolidays' ? Promise.reject(new Error('list down')) : listed(path)))
        }
        resolve({ id: 1, day: '2026-01-02', name: 'New Year', version: 2 })
      }
    }))
    // Like SaveHolidayAction: an update names the holiday by its id, which the
    // move keeps (#1134), and the version the move answered; any other answers
    // 404 or 409, so only a save that follows the moved holiday succeeds.
    .mockImplementation((_path: string, payload: { id?: number, version?: number }) => (payload.id !== 1 || payload.version !== 2
      ? Promise.reject(new Error('No entry for id.'))
      : Promise.resolve({ id: 1, day: '2026-01-02', name: 'NY2', version: 3 })))

  return () => resolveMove()
}

// Opens the inline editor on a grid cell, types the value and commits it with Enter.
async function commitCellEdit(cell: HTMLElement, value: string) {
  cell.focus()
  fireEvent.keyDown(cell, { key: 'Enter' })
  const editor = (await screen.findByRole('textbox')) as HTMLInputElement
  fireEvent.input(editor, { target: { value } })
  fireEvent.keyDown(editor, { key: 'Enter' })
}

// Renders the customer grid with its first save held open: the returned
// resolveFirst() lets it finish; later saves answer as customer "A2".
async function renderCustomersWithHeldSave() {
  mockEndpoints()
  let resolveFirst!: () => void
  postJson
    .mockImplementationOnce(() => new Promise<void>((resolve) => { resolveFirst = () => resolve() })) // 1st save hangs
    .mockResolvedValue([1, 'A2', true, false, [2]])
  const rendered = renderAdmin()
  await waitFor(() => expect(rendered.getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

  return { ...rendered, resolveFirst: () => resolveFirst() }
}

// Renders the customer grid (customer 1 has team 2) with the given team
// catalogue, then opens the inline chip-combobox editor on the "Backend" teams cell.
async function openTeamsCombobox(teams: { id: number; name: string }[]) {
  getJson.mockImplementation((path: string) =>
    path === '/getAllCustomers'
      ? Promise.resolve([{ customer: { id: 1, name: 'ACME', active: true, global: false, teams: [2] } }])
      : path === '/getAllTeams'
        ? Promise.resolve(teams.map((team) => ({ team })))
        : Promise.resolve([]),
  )
  const utils = renderAdmin()
  await waitFor(() => expect(utils.getByRole('gridcell', { name: 'Backend' })).toBeInTheDocument())

  const teamsCell = utils.getByRole('gridcell', { name: 'Backend' })
  teamsCell.focus()
  fireEvent.keyDown(teamsCell, { key: 'Enter' })
  await waitFor(() => expect(teamsCell.querySelector('.combobox-input')).not.toBeNull())

  return { ...utils, teamsCell }
}

afterEach(() => {
  cleanup() // unmount even after a throwing test, so a body-portalled combobox + body-inert can't leak into the next test
  getJson.mockReset()
  postJson.mockReset()
  postMultipart.mockReset()
  vi.restoreAllMocks()
})

describe('Admin', () => {
  it('lists the first entity (customers) and renders relation columns', async () => {
    mockEndpoints()
    const { getByRole, getByText, unmount } = renderAdmin()

    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())
    // teams relation column resolves id 2 → "Backend"
    expect(getByText('Backend')).toBeInTheDocument()

    unmount()
  })

  // #1084: a preset's customer and project belong together, as an entry's do.
  // Serves the preset, plus any catalogue the test overrides, on top of mockEndpoints().
  function mockPresets(preset: Record<string, unknown>, overrides: Record<string, unknown[]> = {}) {
    mockEndpoints()
    const base = getJson.getMockImplementation()!
    const responses: Record<string, unknown[]> = { '/getAllPresets': [{ preset }], ...overrides }
    getJson.mockImplementation((path: string) => (path in responses ? Promise.resolve(responses[path]) : base(path)))
  }

  const twoCustomers = [
    { customer: { id: 1, name: 'ACME', active: true, global: false, teams: [] } },
    { customer: { id: 2, name: 'Globex', active: true, global: false, teams: [] } },
  ]

  // Renders the preset grid and waits until the named cells have resolved.
  async function renderPresetGrid(...cells: string[]) {
    const utils = renderAdmin('/admin/presets')
    for (const name of cells) {
      await waitFor(() => expect(utils.getByRole('gridcell', { name })).toBeInTheDocument())
    }
    return utils
  }

  // Opens the inline editor of the preset's cell in the given column and picks an option.
  async function pickInGrid(container: HTMLElement, colKey: string, option: string) {
    const cell = container.querySelector<HTMLElement>(`td[data-col-key="${colKey}"]`)!
    cell.focus()
    fireEvent.keyDown(cell, { key: 'Enter' })
    fireEvent.click(await screen.findByRole('option', { name: option }))
  }

  // Opens the preset dialog with the given button and returns its project and customer selects.
  async function openPresetDialog(button: string) {
    const utils = await renderPresetGrid('Standup')
    fireEvent.click(utils.getByRole('button', { name: button }))
    const dialog = await screen.findByRole('dialog')
    const project = within(dialog).getByRole('combobox', { name: /Project/ }) as HTMLSelectElement
    const customer = within(dialog).getByRole('combobox', { name: /Customer/ }) as HTMLSelectElement
    return { ...utils, project, customer }
  }

  it('picking a preset\'s project in the grid sets its customer (#1084)', async () => {
    mockPresets({ id: 3, name: 'Standup', customer: 0, project: 0, activity: 5, description: '' })
    postJson.mockResolvedValue({})
    const { container, unmount } = await renderPresetGrid('Standup', 'Dev')

    await pickInGrid(container, 'project', 'Site')

    await waitFor(() =>
      expect(postJson).toHaveBeenCalledWith('/preset/save', expect.objectContaining({ id: 3, customer: 1, project: 4 })),
    )

    unmount()
  })

  it('picking a global project for a preset in the grid keeps its customer (#1084)', async () => {
    mockPresets({ id: 3, name: 'Standup', customer: 1, project: 0, activity: 5, description: '' }, {
      '/getAllProjects': [
        { project: { id: 4, name: 'Site', customer: 1, jiraId: 'ABC', active: true, global: false } },
        { project: { id: 6, name: 'Internal', customer: 2, jiraId: '', active: true, global: true } },
      ],
    })
    postJson.mockResolvedValue({})
    const { container, unmount } = await renderPresetGrid('Standup', 'Dev')

    await pickInGrid(container, 'project', 'Internal')

    await waitFor(() =>
      expect(postJson).toHaveBeenCalledWith('/preset/save', expect.objectContaining({ id: 3, customer: 1, project: 6 })),
    )

    unmount()
  })

  it('changing a preset\'s customer in the grid clears a project of another customer (#1084)', async () => {
    mockPresets({ id: 3, name: 'Standup', customer: 1, project: 4, activity: 5, description: '' }, { '/getAllCustomers': twoCustomers })
    const { container, unmount } = await renderPresetGrid('Site')

    await pickInGrid(container, 'customer', 'Globex')

    await waitFor(() => expect(container.querySelector('td[data-col-key="customer"]')?.textContent).toContain('Globex'))
    expect(container.querySelector('td[data-col-key="project"]')?.textContent).toBe('')
    expect(postJson).not.toHaveBeenCalledWith('/preset/save', expect.anything())

    unmount()
  })

  it('picking a preset\'s project in the dialog sets its customer (#1084)', async () => {
    mockPresets({ id: 3, name: 'Standup', customer: 0, project: 0, activity: 5, description: '' })
    const { project, customer, unmount } = await openPresetDialog('Add')
    await waitFor(() => expect(within(project).getByRole('option', { name: 'Site' })).toBeInTheDocument())

    fireEvent.input(project, { target: { value: '4' } })

    await waitFor(() => expect(customer.value).toBe('1'))

    unmount()
  })

  it('changing a preset\'s customer in the dialog clears a project of another customer (#1084)', async () => {
    mockPresets({ id: 3, name: 'Standup', customer: 1, project: 4, activity: 5, description: '' }, { '/getAllCustomers': twoCustomers })
    const { project, customer, unmount } = await openPresetDialog('Edit: Standup')
    await waitFor(() => expect(within(customer).getByRole('option', { name: 'Globex' })).toBeInTheDocument())
    await waitFor(() => expect(project.value).toBe('4'))

    fireEvent.input(customer, { target: { value: '2' } })

    await waitFor(() => expect(project.value).toBe('0'))

    unmount()
  })

  it('deep-links to an entity via the URL segment (/admin/users)', async () => {
    mockEndpoints()
    const { getByRole, unmount } = renderAdmin('/admin/users')

    // The URL segment selects the entity directly — Users renders, not Customers.
    await waitFor(() => expect(getByRole('gridcell', { name: 'jdoe' })).toBeInTheDocument())
    unmount()
  })

  it('switches entity via the sub-nav', async () => {
    mockEndpoints()
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Users' }))
    await waitFor(() => expect(getByRole('gridcell', { name: 'jdoe' })).toBeInTheDocument())

    unmount()
  })

  it('saves a new customer as typed JSON', async () => {
    mockEndpoints()
    postJson.mockResolvedValue([7, 'New', true, false, []])
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Add' }))
    // The dialog is portalled to document.body (Ark UI); screen queries the
    // whole document, and the name field is the dialog's only textbox.
    const name = (await screen.findByRole('textbox')) as HTMLInputElement
    fireEvent.input(name, { target: { value: 'New' } })
    fireEvent.submit(name.closest('form') as HTMLFormElement)

    await waitFor(() =>
      expect(postJson).toHaveBeenCalledWith('/customer/save', expect.objectContaining({ name: 'New', active: true, global: false })),
    )

    unmount()
  })

  it('does not crash on list rows with a missing or null wrapper', async () => {
    // A prod list row whose rowKey wrapper is absent/null must not crash the
    // grid (regression: it read `.name` off an undefined unwrapped row).
    getJson.mockImplementation((path: string) => {
      switch (path) {
        case '/getAllCustomers':
          return Promise.resolve([
            { customer: { id: 1, name: 'ACME', active: true, global: false, teams: [] } },
            { customer: null },
            {},
          ])
        default:
          return Promise.resolve([])
      }
    })
    const { getByRole, queryAllByRole, unmount } = renderAdmin()

    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())
    // Only the one well-formed customer renders; the malformed rows are dropped.
    expect(queryAllByRole('row')).toHaveLength(2) // header + 1 data row

    unmount()
  })

  it('filters the list by the free-text query', async () => {
    getJson.mockImplementation((path: string) =>
      path === '/getAllCustomers'
        ? Promise.resolve([
            { customer: { id: 1, name: 'ACME', active: true, global: true, teams: [] } },
            { customer: { id: 2, name: 'Globex', active: true, global: true, teams: [] } },
          ])
        : Promise.resolve([]),
    )
    const { getByRole, queryByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    fireEvent.input(getByRole('searchbox'), { target: { value: 'glob' } })

    await waitFor(() => expect(queryByRole('cell', { name: 'ACME' })).not.toBeInTheDocument())
    expect(getByRole('gridcell', { name: 'Globex' })).toBeInTheDocument()

    unmount()
  })

  it('deletes a row after the confirm dialog is accepted', async () => {
    mockEndpoints()
    postJson.mockResolvedValue(null)
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Delete: ACME' }))

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/customer/delete', { id: 1 }))
    unmount()
  })

  it('does not delete when the confirm dialog is cancelled', async () => {
    mockEndpoints()
    vi.spyOn(window, 'confirm').mockReturnValue(false)
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: /^Delete: / }))

    expect(postJson).not.toHaveBeenCalled()
    unmount()
  })

  it('keeps the dialog open and shows the server error message on save failure', async () => {
    mockEndpoints()
    postJson.mockRejectedValue(new ApiError(422, 'Name taken'))
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Add' }))
    const name = (await screen.findByRole('textbox')) as HTMLInputElement
    fireEvent.input(name, { target: { value: 'New' } })
    const form = name.closest('form') as HTMLFormElement
    fireEvent.submit(form)

    // The dialog stays open and shows the server error inside the form.
    await waitFor(() => expect(form.querySelector('[role=alert]')).toHaveTextContent('Name taken'))
    expect(form).toBeInTheDocument()
    unmount()
  })

  it('cycles a column header through ascending, descending and unsorted', async () => {
    mockEndpoints()
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    const header = getByRole('button', { name: /Name/ })
    const th = () => header.closest('th')
    expect(th()).toHaveAttribute('aria-sort', 'none')
    fireEvent.click(header)
    expect(th()).toHaveAttribute('aria-sort', 'ascending')
    fireEvent.click(header)
    expect(th()).toHaveAttribute('aria-sort', 'descending')
    fireEvent.click(header)
    expect(th()).toHaveAttribute('aria-sort', 'none')
    unmount()
  })

  it('shows the load-error fallback when the list request fails', async () => {
    getJson.mockRejectedValue(new ApiError(500, 'boom'))
    const { findByRole, unmount } = renderAdmin()

    expect(await findByRole('alert')).toBeInTheDocument()
    unmount()
  })

  it('has no automatically detectable accessibility violations', async () => {
    mockEndpoints()
    const { container, getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    expect(await axe(container)).toHaveNoViolations()

    unmount()
  })

  it('exposes the new Projects fields and the read-only subtickets column', async () => {
    mockEndpoints()
    const { getByRole, unmount } = renderAdmin('/admin/projects')
    await waitFor(() => expect(getByRole('gridcell', { name: 'Site' })).toBeInTheDocument())

    // The auto-synced subtickets column (read-only) and its last-synced timestamp.
    expect(getByRole('columnheader', { name: 'Subtickets' })).toBeInTheDocument()
    expect(getByRole('columnheader', { name: 'Subtickets synced' })).toBeInTheDocument()

    // The edit modal exposes the three new editable fields.
    fireEvent.click(getByRole('button', { name: /^Edit: / }))
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('Invoice')).toBeInTheDocument()
    expect(within(dialog).getByText('Internal reference')).toBeInTheDocument()
    expect(within(dialog).getByText('External reference')).toBeInTheDocument()

    unmount()
  })

  it('syncs one project\'s subtickets via the per-row action (id in the path)', async () => {
    mockEndpoints()
    postJson.mockResolvedValue({ success: true, subtickets: ['ABC-1', 'ABC-2'] })
    const { getByRole, unmount } = renderAdmin('/admin/projects')
    await waitFor(() => expect(getByRole('gridcell', { name: 'Site' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: /^Sync subtickets: / }))

    // The per-project route carries the id in the path; the body is empty.
    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/projects/4/syncsubtickets', {}))

    unmount()
  })

  it('syncs every project via the toolbar action once the confirm is accepted', async () => {
    mockEndpoints()
    postJson.mockResolvedValue({ success: true })
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const { getByRole, unmount } = renderAdmin('/admin/projects')
    await waitFor(() => expect(getByRole('gridcell', { name: 'Site' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Sync all subtickets' }))

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/projects/syncsubtickets', {}))

    unmount()
  })

  it('shows a partial sync as an alert and clears it after a successful retry', async () => {
    mockEndpoints()
    let finishRetry!: () => void
    postJson.mockResolvedValueOnce({ success: false }).mockImplementationOnce(() =>
      new Promise((resolve) => { finishRetry = () => resolve({ success: true }) }),
    )
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const { getByRole, findByRole, findByText, queryByRole, unmount } = renderAdmin('/admin/projects')
    await waitFor(() => expect(getByRole('gridcell', { name: 'Site' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Sync all subtickets' }))

    expect(await findByRole('alert')).toHaveTextContent('Some projects could not be synced.')

    const retry = getByRole('button', { name: 'Sync all subtickets' })
    fireEvent.click(retry)
    expect(retry).toHaveAttribute('aria-disabled', 'true')
    fireEvent.click(retry)
    expect(postJson).toHaveBeenCalledTimes(2)
    expect(getByRole('alert')).toHaveTextContent('Some projects could not be synced.')
    finishRetry()
    expect(await findByText('Subtickets synced for all active Jira projects with a ticket number.')).toHaveAttribute('role', 'status')
    expect(retry).toHaveAttribute('aria-disabled', 'false')
    expect(queryByRole('alert')).toBeNull()

    unmount()
  })

  it('keeps a failed sync-all as a danger-styled alert for longer than five seconds (#1049)', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    try {
      mockEndpoints()
      postJson.mockResolvedValue({ success: false })
      vi.spyOn(window, 'confirm').mockReturnValue(true)
      const { getByRole, findByRole, container, unmount } = renderAdmin('/admin/projects')
      await waitFor(() => expect(getByRole('gridcell', { name: 'Site' })).toBeInTheDocument())

      fireEvent.click(getByRole('button', { name: 'Sync all subtickets' }))

      const alert = await findByRole('alert')
      expect(alert).toHaveTextContent('Some projects could not be synced.')
      expect(alert).toHaveClass('admin-error-banner')
      expect(container.querySelector('.form-status.is-ok')).toBeNull()

      vi.advanceTimersByTime(6000)
      expect(getByRole('alert')).toHaveTextContent('Some projects could not be synced.')

      unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('reads the projects again after a sync-all that ended early', async () => {
    mockEndpoints()
    postJson.mockRejectedValue(new Error('An internal error occurred.'))
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const { getByRole, findByRole, unmount } = renderAdmin('/admin/projects')
    await waitFor(() => expect(getByRole('gridcell', { name: 'Site' })).toBeInTheDocument())
    const reads = () => getJson.mock.calls.filter(([path]) => String(path).startsWith('/getAllProjects')).length
    const before = reads()

    fireEvent.click(getByRole('button', { name: 'Sync all subtickets' }))

    expect(await findByRole('alert')).toBeInTheDocument()
    await waitFor(() => expect(reads()).toBeGreaterThan(before))

    unmount()
  })

  it('names the failed projects of a sync-all under each reason, and drops them after a success', async () => {
    mockEndpoints()
    const noConnection = 'The Jira connection of pat.lead (project lead) to "Acme Jira" is missing. pat.lead has to open this address: /jira/connect/3'
    postJson.mockResolvedValueOnce({
      success: false,
      synced: 1,
      failed: [
        { project_id: 4, project: 'Support', customer: 'Acme', reason: noConnection },
        { project_id: 5, project: 'Shop', customer: 'Acme', reason: 'Jira could not be reached.' },
        { project_id: 6, project: 'Support', customer: 'Globex', reason: noConnection },
      ],
    }).mockResolvedValueOnce({ success: true, synced: 4, failed: [] })
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const { getByRole, findByRole, queryByRole, unmount } = renderAdmin('/admin/projects')
    await waitFor(() => expect(getByRole('gridcell', { name: 'Site' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Sync all subtickets' }))

    const alert = await findByRole('alert')
    expect(alert).toHaveTextContent('Some projects could not be synced.')
    expect(within(alert).getAllByRole('listitem').map((item) => item.textContent)).toEqual([
      `Support (Acme), Support (Globex): ${noConnection}`,
      'Shop (Acme): Jira could not be reached.',
    ])
    const links = within(alert).getAllByRole('link')
    expect(links.map((link) => [link.textContent, link.getAttribute('href')])).toEqual([['/jira/connect/3', '/jira/connect/3']])
    links[0]!.focus()
    expect(links[0]).toHaveFocus()

    fireEvent.click(getByRole('button', { name: 'Sync all subtickets' }))
    await waitFor(() => expect(queryByRole('alert')).toBeNull())
    expect(postJson).toHaveBeenCalledTimes(2)

    unmount()
  })

  it('syncs the projects that the first request had no time for one by one, with progress and a stop button', async () => {
    mockEndpoints()
    const answers: ((value: unknown) => void)[] = []
    postJson.mockImplementation((path: string) => path === '/projects/syncsubtickets'
      ? Promise.resolve({
        success: false,
        synced: 2,
        failed: [{ project_id: 1, project: 'Old', customer: 'Acme', reason: 'No lead.' }],
        not_tried: [4, 5, 6].map((id) => ({ project_id: id, project: `P${id}`, customer: 'Acme', ticket_system_id: 1 })),
      })
      : new Promise((resolve) => { answers.push(resolve) }))
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const { getByRole, findByRole, queryByRole, unmount } = renderAdmin('/admin/projects')
    await waitFor(() => expect(getByRole('gridcell', { name: 'Site' })).toBeInTheDocument())
    const all = getByRole('button', { name: 'Sync all subtickets' })

    fireEvent.click(all)

    const progress = await findByRole('progressbar', { name: 'Syncing subtickets: 3 of 6 projects' })
    expect(progress).toHaveAttribute('value', '3')
    expect(progress).toHaveAttribute('max', '6')
    expect(postJson).toHaveBeenLastCalledWith('/projects/4/syncsubtickets', {})
    expect(postJson).toHaveBeenCalledTimes(2)

    answers[0]!({ success: true })
    await waitFor(() => expect(getByRole('progressbar')).toHaveAccessibleName('Syncing subtickets: 4 of 6 projects'))
    expect(postJson).toHaveBeenLastCalledWith('/projects/5/syncsubtickets', {})

    const stop = getByRole('button', { name: 'Stop the sync' })
    stop.focus()
    fireEvent.click(stop)
    expect(stop).toHaveAttribute('aria-disabled', 'true')
    answers[1]!({ success: true })

    const alert = await findByRole('alert')
    expect(within(alert).getAllByRole('listitem').map((item) => item.textContent)).toEqual([
      'Old (Acme): No lead.',
      'P6 (Acme): Not synced, because the sync was stopped.',
    ])
    expect(postJson).toHaveBeenCalledTimes(3)
    expect(queryByRole('progressbar')).toBeNull()
    expect(all).toHaveFocus()
    expect(all).toHaveAttribute('aria-disabled', 'false')

    unmount()
  })

  it('reports success when the projects of the second step are synced as well', async () => {
    mockEndpoints()
    postJson.mockImplementation((path: string) => Promise.resolve(path === '/projects/syncsubtickets'
      ? { success: false, synced: 1, failed: [], not_tried: [{ project_id: 4, project: 'P4', customer: 'Acme', ticket_system_id: 1 }] }
      : { success: true }))
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const { getByRole, findByText, queryByRole, unmount } = renderAdmin('/admin/projects')
    await waitFor(() => expect(getByRole('gridcell', { name: 'Site' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Sync all subtickets' }))

    await findByText('Subtickets synced for all active Jira projects with a ticket number.')
    expect(queryByRole('alert')).toBeNull()

    unmount()
  })

  it('sends no more requests after the page is left', async () => {
    mockEndpoints()
    let answer!: (value: unknown) => void
    postJson.mockReturnValue(new Promise((resolve) => { answer = resolve }))
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const { getByRole, unmount } = renderAdmin('/admin/projects')
    await waitFor(() => expect(getByRole('gridcell', { name: 'Site' })).toBeInTheDocument())
    fireEvent.click(getByRole('button', { name: 'Sync all subtickets' }))

    unmount()
    answer({ success: false, synced: 0, failed: [], not_tried: [{ project_id: 4, project: 'P4', customer: 'Acme', ticket_system_id: 1 }] })
    await new Promise((resolve) => { setTimeout(resolve, 20) })

    expect(postJson).toHaveBeenCalledTimes(1)
  })

  it('shows why the sync of one project was refused until it succeeds', async () => {
    mockEndpoints()
    postJson.mockRejectedValueOnce(new ApiError(400, 'The Jira connection of pat.lead (project lead) to "/jira/connect/9" is missing. pat.lead has to open this address: /jira/connect/12'))
      .mockResolvedValueOnce({ success: true, subtickets: ['ABC-1'] })
    const { getByRole, findByRole, findByText, queryByRole, unmount } = renderAdmin('/admin/projects')
    await waitFor(() => expect(getByRole('gridcell', { name: 'Site' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: /^Sync subtickets: / }))

    const alert = await findByRole('alert')
    expect(alert).toHaveTextContent('The Jira connection of pat.lead (project lead) to "/jira/connect/9" is missing. pat.lead has to open this address: /jira/connect/12')
    // Only the address that the server put at the end is a link, not a name that looks like one.
    expect(within(alert).getAllByRole('link').map((link) => link.getAttribute('href'))).toEqual(['/jira/connect/12'])

    fireEvent.click(getByRole('button', { name: /^Sync subtickets: / }))
    await findByText('Synced 1 subtickets.')
    expect(queryByRole('alert')).toBeNull()

    unmount()
  })

  it('does not sync all when the confirm dialog is cancelled', async () => {
    mockEndpoints()
    vi.spyOn(window, 'confirm').mockReturnValue(false)
    const { getByRole, unmount } = renderAdmin('/admin/projects')
    await waitFor(() => expect(getByRole('gridcell', { name: 'Site' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Sync all subtickets' }))
    expect(postJson).not.toHaveBeenCalled()

    unmount()
  })

  it('holidays: the Edit dialog saves a renamed holiday as an update of its id (#1074, #1134)', async () => {
    mockEndpoints()
    postJson.mockResolvedValue({ id: 1, day: '2026-01-01', name: 'New Year!' })
    const { getByRole, unmount } = renderAdmin('/admin/holidays')
    await waitFor(() => expect(getByRole('gridcell', { name: 'New Year' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: /^Edit: / }))
    const dialog = await screen.findByRole('dialog')
    // The day field offers the calendar picker (#572's DateField), not only typing.
    expect(within(dialog).getByRole('button', { name: 'Open calendar' })).toBeInTheDocument()

    fireEvent.input(within(dialog).getByRole('textbox', { name: /Name/ }), { target: { value: 'New Year!' } })
    fireEvent.submit(dialog.querySelector('form') as HTMLFormElement)

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/holiday/save', { id: 1, day: '2026-01-01', name: 'New Year!' }))

    unmount()
  })

  it('holidays delete names the holiday by its id, not its day (#1159)', async () => {
    mockEndpoints()
    postJson.mockResolvedValue({ success: true })
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const { getByRole, unmount } = renderAdmin('/admin/holidays')
    await waitFor(() => expect(getByRole('gridcell', { name: 'New Year' })).toBeInTheDocument())

    // A holiday deleted and stored again on its day has another id: the delete
    // of the listed one cannot remove it.
    fireEvent.click(getByRole('button', { name: /^Delete: / }))
    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/holiday/delete', { id: 1 }))

    unmount()
  })
})

describe('Admin decimal number fields (#1075)', () => {
  // Contract hours and the activity factor are decimals: a 36h week is 7.2h a
  // day. The fields accept a decimal point and a German decimal comma alike.

  // Opens the edit dialog of a stored contract, whose required user and start
  // date are filled, so the browser's validation can only object to the hours.
  // Returns its form and the Monday hours field (stored: 8).
  async function openContractDialog() {
    mockEndpoints()
    const endpoints = getJson.getMockImplementation() as (path: string) => Promise<unknown>
    getJson.mockImplementation((path: string) =>
      path === '/getContracts'
        ? Promise.resolve([{ contract: { id: 9, user_id: 3, start: '2026-01-01', end: '', hours_1: 8, hours_2: 8, hours_3: 8, hours_4: 8, hours_5: 8, hours_6: 0, hours_0: 0 } }])
        : endpoints(path),
    )
    const utils = renderAdmin('/admin/contracts')
    await waitFor(() => expect(utils.getByRole('button', { name: /^Edit: / })).toBeInTheDocument())

    fireEvent.click(utils.getByRole('button', { name: /^Edit: / }))
    const dialog = await screen.findByRole('dialog')

    return {
      ...utils,
      form: dialog.querySelector('form') as HTMLFormElement,
      monday: within(dialog).getByLabelText(/Monday/) as HTMLInputElement,
    }
  }

  // Opens the inline editor on the factor cell ("1.0") of the activity "Dev".
  async function openInlineFactorEditor() {
    mockEndpoints()
    const utils = renderAdmin('/admin/activities')
    await waitFor(() => expect(utils.getByRole('gridcell', { name: 'Dev' })).toBeInTheDocument())

    // The list shows the factor in the browser notation (jsdom: en-US).
    const cell = utils.getByRole('gridcell', { name: '1.0' })
    cell.focus()
    fireEvent.keyDown(cell, { key: 'Enter' })
    const editor = await waitFor(() => {
      const input = cell.querySelector('input.inline-editor')
      expect(input).not.toBeNull()
      return input as HTMLInputElement
    })

    return { ...utils, cell, editor }
  }

  it.each([['7,5', 7.5], ['7.2', 7.2], [' 7,25 ', 7.25]])('saves the contract hours typed as %j as %d', async (typed, expected) => {
    postJson.mockResolvedValue([1])
    const { form, monday, unmount } = await openContractDialog()

    // A full keyboard on touch devices, which can type "7:30" as well as 7.5,
    // and no browser step that refuses 7.5.
    expect(monday.getAttribute('inputmode')).toBeNull()
    fireEvent.input(monday, { target: { value: typed } })
    expect(monday.validity.valid).toBe(true)
    form.requestSubmit()

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/contract/save', expect.objectContaining({ id: 9, hours_1: expected })))

    unmount()
  })

  it('flags a contract hours value that is not a number instead of saving it as 0', async () => {
    const { form, monday, unmount } = await openContractDialog()
    // "7h" is a duration now; minutes past 59 are not.
    fireEvent.input(monday, { target: { value: '7h 75m' } })

    expect(monday.validity.valid).toBe(false)
    expect(monday.value).toBe('7h 75m')
    // requestSubmit runs the browser's constraint validation, as the Save
    // button does; the invalid field stops the submit before any request.
    form.requestSubmit()
    expect(postJson).not.toHaveBeenCalled()

    unmount()
  })

  it('saves the activity factor typed with a decimal comma in the edit dialog', async () => {
    mockEndpoints()
    postJson.mockResolvedValue([5, 'Dev', false, 1.5])
    const { getByRole, unmount } = renderAdmin('/admin/activities')
    await waitFor(() => expect(getByRole('gridcell', { name: 'Dev' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: /^Edit: / }))
    const dialog = await screen.findByRole('dialog')
    const factor = within(dialog).getByRole('textbox', { name: 'Factor' })
    fireEvent.input(factor, { target: { value: '1,5' } })
    fireEvent.submit(dialog.querySelector('form') as HTMLFormElement)

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/activity/save', expect.objectContaining({ id: 5, factor: 1.5 })))

    unmount()
  })

  it('saves the activity factor typed with a decimal comma in the inline grid editor', async () => {
    postJson.mockResolvedValue([5, 'Dev', false, 0.75])
    const { editor, unmount } = await openInlineFactorEditor()

    expect(editor.getAttribute('inputmode')).toBe('decimal')
    fireEvent.input(editor, { target: { value: '0,75' } })
    fireEvent.keyDown(editor, { key: 'Enter' })

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/activity/save', expect.objectContaining({ id: 5, factor: 0.75 })))

    unmount()
  })

  it('keeps the inline factor editor open on Enter when the text is not a number, and saves nothing', async () => {
    const { cell, editor, unmount } = await openInlineFactorEditor()
    fireEvent.input(editor, { target: { value: '1,5x' } })
    fireEvent.keyDown(editor, { key: 'Enter' })

    expect(cell.querySelector('input.inline-editor')).toBe(editor)
    expect(editor.getAttribute('aria-invalid')).toBe('true')
    expect(editor.validity.valid).toBe(false)
    expect(postJson).not.toHaveBeenCalled()

    unmount()
  })
})

describe('Admin number fields read by the browser locale', () => {
  // Number fields read the browser's language: under de-DE "1.000" is a
  // thousand, under en-US "1,000" is. An echo under each field says what was
  // recognized, and hours fields take a duration such as "7:30" too.
  let language: { mockRestore: () => void } | undefined
  function browserLanguage(tag: string) {
    language = vi.spyOn(window.navigator, 'language', 'get').mockReturnValue(tag)
  }
  afterEach(() => {
    language?.mockRestore()
    language = undefined
  })

  const echoOf = (input: HTMLInputElement): HTMLElement | null => {
    const id = input.getAttribute('aria-describedby')

    return id === null ? null : document.getElementById(id)
  }

  async function openDialog(path: string, rows: Record<string, unknown[]>) {
    mockEndpoints()
    const endpoints = getJson.getMockImplementation() as (path: string) => Promise<unknown>
    getJson.mockImplementation((p: string) => (rows[p] !== undefined ? Promise.resolve(rows[p]) : endpoints(p)))
    const utils = renderAdmin(path)
    await waitFor(() => expect(utils.getAllByRole('button', { name: /^Edit: / }).length).toBeGreaterThan(0))
    fireEvent.click(utils.getAllByRole('button', { name: /^Edit: / })[0]!)
    const dialog = await screen.findByRole('dialog')

    return { ...utils, dialog, form: dialog.querySelector('form') as HTMLFormElement }
  }

  const contract = { contract: { id: 9, user_id: 3, start: '2026-01-01', end: '', hours_1: 8, hours_2: 8, hours_3: 8, hours_4: 8, hours_5: 8, hours_6: 0, hours_0: 0 } }

  it('lists contract hours as durations, like the echo', async () => {
    browserLanguage('de-DE')
    mockEndpoints()
    const endpoints = getJson.getMockImplementation() as (path: string) => Promise<unknown>
    getJson.mockImplementation((p: string) => (p === '/getContracts' ? Promise.resolve([{ contract: { ...contract.contract, hours_1: 7.33333 } }]) : endpoints(p)))
    const { getByRole, unmount } = renderAdmin('/admin/contracts')

    await waitFor(() => expect(getByRole('gridcell', { name: '07:20 / 08:00 / 08:00 / 08:00 / 08:00 / 00:00 / 00:00' })).toBeInTheDocument())

    unmount()
  })

  // The CSV export keeps the raw values (dot decimal, decimal hours) that a
  // spreadsheet or script reads back; only the list on screen is formatted.
  async function exportedCsv(path: string, endpoint: string, rows: unknown[], shown: string): Promise<string> {
    mockEndpoints()
    const endpoints = getJson.getMockImplementation() as (path: string) => Promise<unknown>
    getJson.mockImplementation((p: string) => (p === endpoint ? Promise.resolve(rows) : endpoints(p)))
    let blob: Blob | undefined
    const created = vi.spyOn(URL, 'createObjectURL').mockImplementation((b) => {
      blob = b as Blob

      return 'blob:x'
    })
    const revoked = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {})
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
    const { getByRole, unmount } = renderAdmin(path)
    try {
      await waitFor(() => expect(getByRole('gridcell', { name: shown })).toBeInTheDocument())
      fireEvent.click(getByRole('button', { name: 'Export CSV' }))

      return await blob!.text()
    } finally {
      unmount()
      created.mockRestore()
      revoked.mockRestore()
      click.mockRestore()
    }
  }

  it('exports contract hours as decimal hours, not as the durations on screen', async () => {
    browserLanguage('de-DE')
    const text = await exportedCsv('/admin/contracts', '/getContracts', [{ contract: { ...contract.contract, hours_1: 7.33333 } }], '07:20 / 08:00 / 08:00 / 08:00 / 08:00 / 00:00 / 00:00')

    expect(text).toContain('7.33333 / 8 / 8 / 8 / 8 / 0 / 0')
    expect(text).not.toContain('07:20')
  })

  it('exports the activity factor with a dot decimal, not in the browser notation', async () => {
    browserLanguage('de-DE')
    const text = await exportedCsv('/admin/activities', '/getActivities', [{ activity: { id: 5, name: 'Dev', needsTicket: false, factor: 1.125 } }], '1,125')

    expect(text.split('\r\n')[1]).toMatch(/,1\.125$/)
  })

  // Sorting by a number column follows the values, not their text: "1.125"
  // sorts before "1.5", and 7:20 (7.33333) before 7:30.
  const columnTexts = (key: string): string[] => [...document.querySelectorAll(`td[data-col-key="${key}"]`)].map((cell) => cell.textContent ?? '')

  it('sorts the factor column by value', async () => {
    browserLanguage('de-DE')
    mockEndpoints()
    const endpoints = getJson.getMockImplementation() as (path: string) => Promise<unknown>
    const activity = (id: number, name: string, factor: number) => ({ activity: { id, name, needsTicket: false, factor } })
    getJson.mockImplementation((p: string) => (p === '/getActivities' ? Promise.resolve([activity(1, 'A', 1.5), activity(2, 'B', 10), activity(3, 'C', 1.125), activity(4, 'D', 0.75)]) : endpoints(p)))
    const { getByRole, unmount } = renderAdmin('/admin/activities')
    await waitFor(() => expect(getByRole('gridcell', { name: '1,125' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: /Factor/ }))
    expect(columnTexts('factor')).toEqual(['0,75', '1,125', '1,5', '10,0'])
    fireEvent.click(getByRole('button', { name: /Factor/ }))
    expect(columnTexts('factor')).toEqual(['10,0', '1,5', '1,125', '0,75'])

    unmount()
  })

  it('sorts a text column the same way whatever order the rows arrive in', async () => {
    // Names that look partly like numbers: a comparator mixing numeric and
    // text comparison has no total order here ("1.125" < "1.5" < "1.10a" < "1.125").
    const orders = [['1.125', '1.5', '1.10a'], ['1.5', '1.10a', '1.125'], ['1.10a', '1.125', '1.5'], ['1.125', '1.10a', '1.5']]
    for (const names of orders) {
      getJson.mockImplementation((path: string) =>
        path === '/getAllCustomers'
          ? Promise.resolve(names.map((name, i) => ({ customer: { id: i + 1, name, active: true, global: false, teams: [] } })))
          : Promise.resolve([]),
      )
      const { getByRole, unmount } = renderAdmin()
      await waitFor(() => expect(getByRole('gridcell', { name: '1.10a' })).toBeInTheDocument())
      fireEvent.click(getByRole('button', { name: /Name/ }))
      expect(columnTexts('name')).toEqual(['1.5', '1.10a', '1.125'])
      unmount()
    }
  })

  it('sorts contract hours by the stored hours per day, sub-minute values included', async () => {
    browserLanguage('de-DE')
    mockEndpoints()
    const endpoints = getJson.getMockImplementation() as (path: string) => Promise<unknown>
    const week = (id: number, monday: number, tuesday: number) => ({ contract: { ...contract.contract, id, hours_1: monday, hours_2: tuesday } })
    getJson.mockImplementation((p: string) => (p === '/getContracts' ? Promise.resolve([week(1, 8, 8), week(2, 7.999, 9), week(3, 8, 7.5), week(4, 7.5, 8), week(5, 7.25, 8)]) : endpoints(p)))
    const { getByRole, unmount } = renderAdmin('/admin/contracts')
    await waitFor(() => expect(columnTexts('hours_summary')).toHaveLength(5))

    fireEvent.click(getByRole('button', { name: /Hours \(Mon/ }))
    expect(columnTexts('hours_summary').map((text) => text.split(' / ').slice(0, 2).join(' / '))).toEqual([
      '07:15 / 08:00',
      '07:30 / 08:00',
      '08:00 (7,999) / 09:00',
      '08:00 / 07:30',
      '08:00 / 08:00',
    ])

    unmount()
  })

  it('sorts the contract hours column by the durations shown', async () => {
    browserLanguage('de-DE')
    mockEndpoints()
    const endpoints = getJson.getMockImplementation() as (path: string) => Promise<unknown>
    const withMonday = (id: number, hours: number) => ({ contract: { ...contract.contract, id, hours_1: hours } })
    getJson.mockImplementation((p: string) => (p === '/getContracts' ? Promise.resolve([withMonday(1, 7.5), withMonday(2, 7.33333), withMonday(3, 10)]) : endpoints(p)))
    const { getByRole, unmount } = renderAdmin('/admin/contracts')
    await waitFor(() => expect(columnTexts('hours_summary')).toHaveLength(3))

    fireEvent.click(getByRole('button', { name: /Hours \(Mon/ }))
    expect(columnTexts('hours_summary').map((text) => text.slice(0, 5))).toEqual(['07:20', '07:30', '10:00'])

    unmount()
  })

  it('starts an hours value that is no short decimal as its duration', async () => {
    browserLanguage('de-DE')
    postJson.mockResolvedValue([1])
    // 7:20 as the database returns it (a single-precision float).
    const stored = { contract: { ...contract.contract, hours_1: 7.33333 } }
    const { dialog, form, unmount } = await openDialog('/admin/contracts', { '/getContracts': [stored] })
    const monday = within(dialog).getByRole('textbox', { name: 'Monday (h)' }) as HTMLInputElement
    expect(monday.value).toBe('7:20')
    expect(echoOf(monday)?.textContent).toBe('= 07:20 h')

    // Untouched, the stored value goes back unchanged.
    form.requestSubmit()
    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/contract/save', expect.objectContaining({ hours_1: 7.33333 })))

    unmount()
  })

  it('echoes a duration typed into a contract hours field and saves it as decimal hours', async () => {
    browserLanguage('de-DE')
    postJson.mockResolvedValue([1])
    const { dialog, form, unmount } = await openDialog('/admin/contracts', { '/getContracts': [contract] })
    const monday = within(dialog).getByRole('textbox', { name: 'Monday (h)' }) as HTMLInputElement
    expect(monday.getAttribute('placeholder')).toBe('e.g. 7:30')
    // The stored value is echoed before anything is typed.
    expect(echoOf(monday)?.textContent).toBe('= 08:00 h')

    fireEvent.input(monday, { target: { value: '7:30' } })
    expect(echoOf(monday)?.textContent).toBe('= 07:30 h')
    expect(monday.validity.valid).toBe(true)
    // The echo describes the field; it is not part of its name.
    expect(within(dialog).getByRole('textbox', { name: 'Monday (h)', description: '= 07:30 h' })).toBe(monday)

    fireEvent.input(monday, { target: { value: '7,25' } })
    expect(echoOf(monday)?.textContent).toBe('= 07:15 h')
    expect(monday.value).toBe('7,25')

    // No whole minute: the echo keeps the decimal that is saved.
    fireEvent.input(monday, { target: { value: '7,999' } })
    expect(echoOf(monday)?.textContent).toBe('= 08:00 h (7,999)')

    fireEvent.input(monday, { target: { value: '7h 30m' } })
    form.requestSubmit()
    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/contract/save', expect.objectContaining({ id: 9, hours_1: 7.5 })))

    unmount()
  })

  it('shows the error in the echo for hours that are not a duration, and no echo when empty', async () => {
    browserLanguage('de-DE')
    const { dialog, form, unmount } = await openDialog('/admin/contracts', { '/getContracts': [contract] })
    const monday = within(dialog).getByRole('textbox', { name: 'Monday (h)' }) as HTMLInputElement

    fireEvent.input(monday, { target: { value: '7:75' } })
    expect(monday.validity.valid).toBe(false)
    expect(monday.validationMessage).toBe('Enter a duration, for example 7:30, 7h 30m or 7,5.')
    expect(echoOf(monday)?.textContent).toBe(monday.validationMessage)
    expect(echoOf(monday)?.className).toBe('field-hint field-echo is-invalid')
    fireEvent.input(monday, { target: { value: '7:30' } })
    expect(echoOf(monday)?.className).toBe('field-hint field-echo')

    fireEvent.input(monday, { target: { value: '' } })
    expect(echoOf(monday)).toBeNull()
    expect(monday.validity.valid).toBe(true)

    fireEvent.input(monday, { target: { value: '7:75' } })
    form.requestSubmit()
    expect(postJson).not.toHaveBeenCalled()

    unmount()
  })

  it('starts the factor field in the browser notation and echoes grouping as a number', async () => {
    browserLanguage('de-DE')
    postJson.mockResolvedValue([5, 'Dev', false, 1000])
    const { dialog, form, unmount } = await openDialog('/admin/activities', { '/getActivities': [{ activity: { id: 5, name: 'Dev', needsTicket: false, factor: 1.125 } }] })
    const factor = [...dialog.querySelectorAll<HTMLInputElement>('input[inputmode="decimal"]')].at(-1)!
    // "1.125" would read as 1125 under de-DE.
    expect(factor.value).toBe('1,125')
    expect(factor.getAttribute('placeholder')).toBe('e.g. 1,5')

    fireEvent.input(factor, { target: { value: '1,5' } })
    expect(echoOf(factor)?.textContent).toBe('= 1,5')
    fireEvent.input(factor, { target: { value: 'abc' } })
    expect(echoOf(factor)?.textContent).toBe('Enter a number, for example 1,5.')
    // A grouped thousand follows the locale, and the echo shows it unambiguously.
    fireEvent.input(factor, { target: { value: '1.000' } })
    expect(echoOf(factor)?.textContent).toBe('= 1.000,0')
    form.requestSubmit()
    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/activity/save', expect.objectContaining({ id: 5, factor: 1000 })))

    unmount()
  })

  it('reads the factor by en-US in the dialog: a comma groups, a lone decimal comma is habit', async () => {
    browserLanguage('en-US')
    const { dialog, unmount } = await openDialog('/admin/activities', { '/getActivities': [{ activity: { id: 5, name: 'Dev', needsTicket: false, factor: 1.125 } }] })
    const factor = [...dialog.querySelectorAll<HTMLInputElement>('input[inputmode="decimal"]')].at(-1)!
    expect(factor.value).toBe('1.125')
    fireEvent.input(factor, { target: { value: '1,000' } })
    expect(echoOf(factor)?.textContent).toBe('= 1,000.0')
    fireEvent.input(factor, { target: { value: '1,5' } })
    expect(echoOf(factor)?.textContent).toBe('= 1.5')

    unmount()
  })

  it('starts the inline factor editor in the browser notation, echoes the value and keeps a stored value on Enter', async () => {
    browserLanguage('de-DE')
    mockEndpoints()
    const endpoints = getJson.getMockImplementation() as (path: string) => Promise<unknown>
    getJson.mockImplementation((p: string) => (p === '/getActivities' ? Promise.resolve([{ activity: { id: 5, name: 'Dev', needsTicket: false, factor: 1.125 } }]) : endpoints(p)))
    const { getByRole, unmount } = renderAdmin('/admin/activities')
    await waitFor(() => expect(getByRole('gridcell', { name: 'Dev' })).toBeInTheDocument())
    const cell = getByRole('gridcell', { name: '1,125' })
    cell.focus()
    fireEvent.keyDown(cell, { key: 'Enter' })
    const editor = await waitFor(() => {
      const input = cell.querySelector('input.inline-editor')
      expect(input).not.toBeNull()
      return input as HTMLInputElement
    })

    expect(editor.value).toBe('1,125')
    expect(editor.getAttribute('placeholder')).toBe('e.g. 1,5')
    expect(echoOf(editor)?.textContent).toBe('= 1,125')
    // The echo describes the editor and, like the dialog's echo, is hidden as
    // cell content, so a screen reader does not read it a second time.
    expect(editor).toHaveAccessibleDescription('= 1,125')
    expect(isInaccessible(echoOf(editor)!)).toBe(true)
    expect(cell).toHaveAccessibleName('Factor')
    fireEvent.input(editor, { target: { value: '0,75' } })
    expect(echoOf(editor)?.textContent).toBe('= 0,75')
    expect(echoOf(editor)?.className).toBe('inline-number-echo')
    fireEvent.input(editor, { target: { value: '0,75x' } })
    expect(echoOf(editor)?.textContent).toBe('Enter a number, for example 1,5.')
    expect(echoOf(editor)?.className).toBe('inline-number-echo is-invalid')
    fireEvent.input(editor, { target: { value: '' } })
    expect(echoOf(editor)).toBeNull()

    unmount()
  })

  it('saves nothing on Enter in an untouched inline factor cell under de-DE', async () => {
    browserLanguage('de-DE')
    postJson.mockResolvedValue([5, 'Dev', false, 1.125])
    mockEndpoints()
    const endpoints = getJson.getMockImplementation() as (path: string) => Promise<unknown>
    getJson.mockImplementation((p: string) => (p === '/getActivities' ? Promise.resolve([{ activity: { id: 5, name: 'Dev', needsTicket: false, factor: 1.125 } }]) : endpoints(p)))
    const { getByRole, unmount } = renderAdmin('/admin/activities')
    await waitFor(() => expect(getByRole('gridcell', { name: 'Dev' })).toBeInTheDocument())
    const cell = getByRole('gridcell', { name: '1,125' })
    cell.focus()
    fireEvent.keyDown(cell, { key: 'Enter' })
    const editor = await waitFor(() => {
      const input = cell.querySelector('input.inline-editor')
      expect(input).not.toBeNull()
      return input as HTMLInputElement
    })

    // The seed must read back as 1.125; "1.125" would be 1125 under de-DE.
    fireEvent.keyDown(editor, { key: 'Enter' })
    await waitFor(() => expect(cell.querySelector('input.inline-editor')).toBeNull())
    await new Promise((resolve) => setTimeout(resolve, 50))
    expect(postJson).not.toHaveBeenCalled()

    unmount()
  })
})

describe('Admin inline cell editing', () => {
  it('auto-saves a complete row on commit (no need to leave the row)', async () => {
    mockEndpoints() // the customer row has its required name → editing keeps it complete
    postJson.mockResolvedValue([1, 'ACME2', true, false, [2]])
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    const cell = getByRole('gridcell', { name: 'ACME' })
    cell.focus()
    fireEvent.keyDown(cell, { key: 'Enter' })

    const editor = (await screen.findByRole('textbox')) as HTMLInputElement
    fireEvent.input(editor, { target: { value: 'ACME2' } })
    fireEvent.keyDown(editor, { key: 'Enter' }) // commit → row complete → auto-save

    // Saved on commit — no row-leave needed.
    await waitFor(() =>
      expect(postJson).toHaveBeenCalledWith('/customer/save', expect.objectContaining({ id: 1, name: 'ACME2', active: true, global: false })),
    )

    unmount()
  })

  // Opening the ACME name cell, then leaving it via `exitKey` without changing
  // the value, must leave the row clean: no save, no warning tint, and the disk
  // (force-save) stays hidden in its reserved slot.
  async function expectRowStaysCleanAfter(exitKey: 'Enter' | 'Escape') {
    mockEndpoints()
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    const cell = getByRole('gridcell', { name: 'ACME' })
    const row = cell.closest('tr') as HTMLTableRowElement
    cell.focus()
    fireEvent.keyDown(cell, { key: 'Enter' }) // open the editor (seeds a draft)
    const editor = (await screen.findByRole('textbox')) as HTMLInputElement
    fireEvent.keyDown(editor, { key: exitKey })

    await waitFor(() => expect(screen.queryByRole('textbox')).not.toBeInTheDocument())
    expect(postJson).not.toHaveBeenCalled()
    expect(row.classList.contains('is-dirty')).toBe(false)
    const disk = row.querySelector('.is-unsaved') as HTMLElement
    expect(disk).not.toBeNull()
    expect(disk.classList.contains('action-slot-hidden')).toBe(true)

    unmount()
  }

  it('committing a cell without changing it leaves the row clean (no save, no dirty cues)', () =>
    expectRowStaysCleanAfter('Enter'))

  it('does not mark the row dirty or save when a cell is opened then cancelled (Escape)', () =>
    expectRowStaysCleanAfter('Escape'))

  it('seeds the editor with the printable key that opened it', async () => {
    mockEndpoints()
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    const cell = getByRole('gridcell', { name: 'ACME' })
    cell.focus()
    fireEvent.keyDown(cell, { key: 'Z' })

    const editor = (await screen.findByRole('textbox')) as HTMLInputElement
    await waitFor(() => expect(editor.value).toBe('Z'))

    unmount()
  })

  it('auto-saves a checkbox edit immediately, without leaving the row', async () => {
    mockEndpoints()
    postJson.mockResolvedValue([1, 'ACME', true, true, [2]])
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    // Toggle the "global" checkbox cell (No → on) on the (complete) ACME row.
    // The boolean cell's accessible name is its visually-hidden Yes/No text.
    const globalCell = getByRole('gridcell', { name: 'No' })
    globalCell.focus()
    fireEvent.keyDown(globalCell, { key: 'Enter' })
    const check = await waitFor(() => {
      const el = globalCell.querySelector<HTMLInputElement>('input[type="checkbox"]')
      if (!el) throw new Error('inline checkbox not mounted yet')

      return el
    })
    fireEvent.click(check)
    fireEvent.keyDown(check, { key: 'Enter' }) // commit → row complete → auto-save

    await waitFor(() =>
      expect(postJson).toHaveBeenCalledWith('/customer/save', expect.objectContaining({ global: true })),
    )

    unmount()
  })

  it('cancels an edit on Escape without saving', async () => {
    mockEndpoints()
    const { getByRole, queryByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    const cell = getByRole('gridcell', { name: 'ACME' })
    cell.focus()
    fireEvent.keyDown(cell, { key: 'Enter' })
    const editor = (await screen.findByRole('textbox')) as HTMLInputElement
    fireEvent.input(editor, { target: { value: 'Discarded' } })
    fireEvent.keyDown(editor, { key: 'Escape' })

    await waitFor(() => expect(queryByRole('textbox')).not.toBeInTheDocument())
    expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument()
    ;(getByRole('searchbox') as HTMLElement).focus()
    expect(postJson).not.toHaveBeenCalled()

    unmount()
  })

  it('inline-edits the teams multiselect as a chip combobox (not the modal)', async () => {
    const { teamsCell, unmount } = await openTeamsCombobox([
      { id: 2, name: 'Backend' },
      { id: 3, name: 'Frontend' },
    ])

    // The teams cell opens an inline filterable combobox, not the modal; the
    // current team renders as a chip and the option list shows the catalogue.
    // (add/remove/commit behaviour is unit-tested in chipSelect.test.tsx + e2e.)
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(within(teamsCell).getByRole('listitem')).toHaveTextContent('Backend')
    expect(await screen.findByRole('option', { name: 'Frontend' })).toBeInTheDocument()

    unmount()
  })


  it('renders selected teams as read-only chips in display mode (not just when editing)', async () => {
    getJson.mockImplementation((path: string) =>
      path === '/getAllCustomers'
        ? Promise.resolve([{ customer: { id: 1, name: 'ACME', active: true, global: false, teams: [2] } }])
        : path === '/getAllTeams'
          ? Promise.resolve([{ team: { id: 2, name: 'Backend' } }])
          : Promise.resolve([]),
    )
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'Backend' })).toBeInTheDocument())

    // The teams cell shows a chip without being edited (no editor mounted).
    const cell = getByRole('gridcell', { name: 'Backend' })
    expect(cell.querySelector('.inline-tags.is-readonly .tag')).not.toBeNull()
    expect(cell.querySelector('input, select, button')).toBeNull()

    unmount()
  })

  it('keeps focus on the cell after Enter by default (stay, does not move down)', async () => {
    getJson.mockImplementation((path: string) =>
      path === '/getAllCustomers'
        ? Promise.resolve([
            { customer: { id: 1, name: 'ACME', active: true, global: false, teams: [] } },
            { customer: { id: 2, name: 'Globex', active: true, global: false, teams: [] } },
          ])
        : Promise.resolve([]),
    )
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    const cell = getByRole('gridcell', { name: 'ACME' })
    cell.focus()
    fireEvent.keyDown(cell, { key: 'Enter' })
    const editor = (await screen.findByRole('textbox')) as HTMLInputElement
    fireEvent.input(editor, { target: { value: 'ACME9' } })
    fireEvent.keyDown(editor, { key: 'Enter' }) // default: commit + stay

    await waitFor(() => expect(screen.queryByRole('textbox')).not.toBeInTheDocument())
    // Focus stayed on the row-1 name cell — it did not drop to Globex (row 2).
    const active = document.activeElement as HTMLElement
    expect(active.getAttribute('data-row-id')).toBe('1')
    expect(active.getAttribute('data-col-key')).toBe('name')
    unmount()
  })

  it('surfaces a failed auto-save error and keeps the edited value (draft retained)', async () => {
    mockEndpoints()
    postJson.mockRejectedValue(new ApiError(422, 'Name taken'))
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    const cell = getByRole('gridcell', { name: 'ACME' })
    cell.focus()
    fireEvent.keyDown(cell, { key: 'Enter' })
    const editor = (await screen.findByRole('textbox')) as HTMLInputElement
    fireEvent.input(editor, { target: { value: 'ACME2' } })
    fireEvent.keyDown(editor, { key: 'Enter' }) // commit → auto-save attempt

    // Auto-save fires on the now-complete row; its failure is surfaced (no longer
    // silent) so a genuine server rejection on a complete row isn't hidden.
    await waitFor(() => expect(getByRole('alert')).toHaveTextContent('Name taken'))
    // The edited value is retained (not rolled back) so it isn't lost.
    expect(getByRole('gridcell', { name: 'ACME2' })).toBeInTheDocument()

    unmount()
  })

  it('hands a pending inline draft to the modal instead of stale row data', async () => {
    mockEndpoints()
    // The save fails, so the auto-save keeps the draft dirty (rather than
    // clearing it), letting us verify the still-pending draft seeds the modal.
    postJson.mockRejectedValue(new ApiError(422, 'nope'))
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    const cell = getByRole('gridcell', { name: 'ACME' })
    cell.focus()
    fireEvent.keyDown(cell, { key: 'Enter' })
    const inlineEditor = (await screen.findByRole('textbox')) as HTMLInputElement
    fireEvent.input(inlineEditor, { target: { value: 'ACME-DIRTY' } })
    fireEvent.keyDown(inlineEditor, { key: 'Enter' }) // commit → auto-save (quiet fail → draft kept)
    await waitFor(() => expect(postJson).toHaveBeenCalled())

    // Opening the modal must seed from the still-pending draft (the edited value),
    // not the stale list row.
    fireEvent.click(getByRole('button', { name: /^Edit: / }))
    const modalName = (await screen.findByRole('textbox')) as HTMLInputElement
    await waitFor(() => expect(modalName).toHaveValue('ACME-DIRTY'))

    unmount()
  })

  it('does not drop an edit committed while an auto-save is in flight', async () => {
    const { getByRole, unmount, resolveFirst } = await renderCustomersWithHeldSave()

    // Edit name → A1 → commit. The complete row auto-saves, but the POST hangs.
    const cell = getByRole('gridcell', { name: 'ACME' })
    cell.focus()
    fireEvent.keyDown(cell, { key: 'Enter' })
    let editor = (await screen.findByRole('textbox')) as HTMLInputElement
    fireEvent.input(editor, { target: { value: 'A1' } })
    fireEvent.keyDown(editor, { key: 'Enter' })
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(1))

    // Edit the same cell again → A2 → commit WHILE the first save is still in flight.
    const dirtyCell = getByRole('gridcell', { name: 'A1' })
    dirtyCell.focus()
    fireEvent.keyDown(dirtyCell, { key: 'Enter' })
    editor = (await screen.findByRole('textbox')) as HTMLInputElement
    fireEvent.input(editor, { target: { value: 'A2' } })
    fireEvent.keyDown(editor, { key: 'Enter' })

    // The first save resolves; the A2 edit must NOT be dropped — it re-saves.
    resolveFirst()
    await waitFor(() =>
      expect(postJson).toHaveBeenLastCalledWith('/customer/save', expect.objectContaining({ name: 'A2' })),
    )

    unmount()
  })

  // A save answers with the row as it was stored; the list refetched after it can
  // already hold another admin's later change. An edit made during the save goes
  // out over the refetched row, so its follow-up save does not undo that change.
  it.each([
    ['an answer without the changed field', { id: 6, name: 'J1', type: 'JIRA', url: 'https://x' }, false],
    ['an answer holding the field as stored before the change', { id: 6, name: 'J1', type: 'JIRA', bookTime: true, url: 'https://x' }, false],
    ['an editor left open during the save, committed after it', { id: 6, name: 'J1', type: 'JIRA', url: 'https://x' }, true],
  ])('keeps a change listed after a save when an edit made during the save goes out (%s)', async (_case, answer, commitAfter) => {
    mockEndpoints()
    const listed = getJson.getMockImplementation() as (path: string) => Promise<unknown>
    let ticketSystem = { id: 6, name: 'Jira', type: 'JIRA', bookTime: true, url: 'https://x' }
    getJson.mockImplementation((path: string) => (path === '/getTicketSystems' ? Promise.resolve([{ ticketSystem }]) : listed(path)))
    let finishFirst!: () => void
    postJson
      .mockImplementationOnce(() => new Promise((resolve) => {
        finishFirst = () => {
          // Another admin turns booking off after this save was stored.
          ticketSystem = { ...ticketSystem, name: 'J1', bookTime: false }
          resolve(answer)
        }
      }))
      .mockImplementation((_path: string, payload: Record<string, unknown>) => Promise.resolve({ ...payload, id: 6 }))
    const { getByRole, unmount } = renderAdmin('/admin/ticketsystems')
    await waitFor(() => expect(getByRole('gridcell', { name: 'Jira' })).toBeInTheDocument())

    await commitCellEdit(getByRole('gridcell', { name: 'Jira' }), 'J1')
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(1))
    if (commitAfter) {
      const cell = getByRole('gridcell', { name: 'https://x' })
      cell.focus()
      fireEvent.keyDown(cell, { key: 'Enter' })
      await screen.findByRole('textbox')
      finishFirst()
      await screen.findByText('Saved.') // the save settled, after its refetch
      // The refetched row renders anew, and the editor open on it with it.
      const editor = (await screen.findByRole('textbox')) as HTMLInputElement
      expect(editor.value).toBe('https://x')
      fireEvent.input(editor, { target: { value: 'https://y' } })
      fireEvent.keyDown(editor, { key: 'Enter' })
    } else {
      await commitCellEdit(getByRole('gridcell', { name: 'https://x' }), 'https://y')
      finishFirst()
    }

    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(2))
    expect(postJson).toHaveBeenLastCalledWith('/ticketsystem/save', expect.objectContaining({ name: 'J1', url: 'https://y', bookTime: false }))

    unmount()
  })

  it('saves a refused row to its own entity when the grid is left for another one (#1116)', async () => {
    mockEndpoints()
    postJson
      .mockRejectedValueOnce(new ApiError(422, 'refused')) // the auto-save fails, the row stays unsaved
      .mockResolvedValue([1, 'A1', true, false, [2]])
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    await commitCellEdit(getByRole('gridcell', { name: 'ACME' }), 'A1')
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(1))

    // Leaving the customers for the users saves the unsaved customer row. It
    // must go to the customer endpoint: posted to the users' one, it would
    // overwrite an unrelated user with the same id.
    fireEvent.click(getByRole('button', { name: 'Users' }))
    await waitFor(() => expect(getByRole('gridcell', { name: 'jdoe' })).toBeInTheDocument())
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(2))
    expect(postJson).toHaveBeenLastCalledWith('/customer/save', expect.objectContaining({ name: 'A1' }))
    expect(postJson).not.toHaveBeenCalledWith('/user/save', expect.anything())

    unmount()
  })

  it('saves an edit made during a save to its own entity once that save is done after a switch (#1096, #1116)', async () => {
    const { getByRole, unmount, resolveFirst } = await renderCustomersWithHeldSave()

    await commitCellEdit(getByRole('gridcell', { name: 'ACME' }), 'A1')
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(1))

    // A second edit while the first save runs, then a switch to Users.
    await commitCellEdit(getByRole('gridcell', { name: 'A1' }), 'A2')
    fireEvent.click(getByRole('button', { name: 'Users' }))
    await waitFor(() => expect(getByRole('gridcell', { name: 'jdoe' })).toBeInTheDocument())

    resolveFirst()
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(2))
    expect(postJson).toHaveBeenLastCalledWith('/customer/save', expect.objectContaining({ name: 'A2' }))
    expect(postJson).not.toHaveBeenCalledWith('/user/save', expect.anything())

    unmount()
  })

  it('holidays: a name committed while a day move is saving follows the moved row (#1074)', async () => {
    const resolveMove = mockHolidayMoveInFlight()
    const { getByRole, unmount } = renderAdmin('/admin/holidays')
    await waitFor(() => expect(getByRole('gridcell', { name: 'New Year' })).toBeInTheDocument())

    // Move the holiday to the next day → commit → the complete row auto-saves; the POST hangs.
    const row = getByRole('gridcell', { name: 'New Year' }).closest('tr') as HTMLTableRowElement
    await commitCellEdit(row.querySelector('td[data-col-key="day"]') as HTMLElement, '2026-01-02')
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(1))
    expect(postJson).toHaveBeenLastCalledWith('/holiday/save', { id: 1, day: '2026-01-02', name: 'New Year', version: 1 })

    // Rename the same row WHILE the move is still in flight.
    await commitCellEdit(getByRole('gridcell', { name: 'New Year' }), 'NY2')

    // The move lands: the rename re-saves as an update of the holiday's id, from
    // the version the move answered (a stale one would 409 and drop the rename).
    resolveMove()
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(2))
    expect(postJson).toHaveBeenLastCalledWith('/holiday/save', { id: 1, day: '2026-01-02', name: 'NY2', version: 2 })
    await waitFor(() => expect(getByRole('gridcell', { name: 'NY2' })).toBeInTheDocument())
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()

    unmount()
  })

  it('holidays: a name committed while a day move is saving follows the moved row out of the filter (#1074)', async () => {
    const resolveMove = mockHolidayMoveInFlight()
    const { getByRole, unmount } = renderAdmin('/admin/holidays')
    await waitFor(() => expect(getByRole('gridcell', { name: 'New Year' })).toBeInTheDocument())

    // The list is filtered by the holiday's day: once moved, the refetch no longer
    // shows it, and the rename must still follow it to its new day.
    fireEvent.input(getByRole('searchbox'), { target: { value: '2026-01-01' } })

    const row = getByRole('gridcell', { name: 'New Year' }).closest('tr') as HTMLTableRowElement
    await commitCellEdit(row.querySelector('td[data-col-key="day"]') as HTMLElement, '2026-01-02')
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(1))

    await commitCellEdit(getByRole('gridcell', { name: 'New Year' }), 'NY2')

    resolveMove()
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(2))
    expect(postJson).toHaveBeenLastCalledWith('/holiday/save', { id: 1, day: '2026-01-02', name: 'NY2', version: 2 })

    unmount()
  })

  it('holidays: a name committed while a day move is saving follows the moved row when the refetch fails (#1074)', async () => {
    const resolveMove = mockHolidayMoveInFlight(true)
    const { getByRole, unmount } = renderAdmin('/admin/holidays')
    await waitFor(() => expect(getByRole('gridcell', { name: 'New Year' })).toBeInTheDocument())

    const row = getByRole('gridcell', { name: 'New Year' }).closest('tr') as HTMLTableRowElement
    await commitCellEdit(row.querySelector('td[data-col-key="day"]') as HTMLElement, '2026-01-02')
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(1))

    await commitCellEdit(getByRole('gridcell', { name: 'New Year' }), 'NY2')

    // The move lands but the list cannot be reloaded: the save's own answer names
    // the holiday's new day, so the rename still updates it there.
    resolveMove()
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(2))
    expect(postJson).toHaveBeenLastCalledWith('/holiday/save', { id: 1, day: '2026-01-02', name: 'NY2', version: 2 })
    await expect(postJson.mock.results[1]!.value).resolves.toEqual({ id: 1, day: '2026-01-02', name: 'NY2', version: 3 })

    unmount()
  })

  it('holidays: a moved holiday is listed under its new day when the refetch fails, and a later edit updates it there (#1074)', async () => {
    const resolveMove = mockHolidayMoveInFlight(true)
    const { getByRole, unmount } = renderAdmin('/admin/holidays')
    await waitFor(() => expect(getByRole('gridcell', { name: 'New Year' })).toBeInTheDocument())

    const row = getByRole('gridcell', { name: 'New Year' }).closest('tr') as HTMLTableRowElement
    await commitCellEdit(row.querySelector('td[data-col-key="day"]') as HTMLElement, '2026-01-02')
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(1))
    resolveMove()

    // The list cannot be reloaded, so the grid shows the save's answer: the row
    // under its new day, not the stale row under the day it left.
    await waitFor(() => expect(document.querySelector('td[data-row-id="1"][data-col-key="day"]')?.textContent).toContain('2026-01-02'))
    expect(document.querySelectorAll('td[data-col-key="day"]')).toHaveLength(1)

    // A new edit on the moved row seeds its new day as the holiday it updates.
    await commitCellEdit(getByRole('gridcell', { name: 'New Year' }), 'NY2')
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(2))
    expect(postJson).toHaveBeenLastCalledWith('/holiday/save', { id: 1, day: '2026-01-02', name: 'NY2', version: 2 })
    await expect(postJson.mock.results[1]!.value).resolves.toEqual({ id: 1, day: '2026-01-02', name: 'NY2', version: 3 })

    unmount()
  })
})

describe('Admin list — inactive filter, paging, CSV export', () => {
  it('hides inactive records by default and reveals them via the toggle', async () => {
    getJson.mockImplementation((path: string) =>
      path === '/getAllCustomers'
        ? Promise.resolve([
            { customer: { id: 1, name: 'ActiveCo', active: true, global: false, teams: [] } },
            { customer: { id: 2, name: 'GoneCo', active: false, global: false, teams: [] } },
          ])
        : Promise.resolve([]),
    )
    const { getByRole, queryByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ActiveCo' })).toBeInTheDocument())

    expect(queryByRole('gridcell', { name: 'GoneCo' })).not.toBeInTheDocument()
    fireEvent.click(getByRole('checkbox', { name: 'Show inactive' }))
    await waitFor(() => expect(getByRole('gridcell', { name: 'GoneCo' })).toBeInTheDocument())

    unmount()
  })

  it('pages a long list and Next advances to the following page', async () => {
    const many = Array.from({ length: 75 }, (_, i) => ({
      customer: { id: i + 1, name: `C${String(i + 1).padStart(3, '0')}`, active: true, global: false, teams: [] },
    }))
    getJson.mockImplementation((path: string) => (path === '/getAllCustomers' ? Promise.resolve(many) : Promise.resolve([])))
    const { getByRole, queryByRole, getAllByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'C001' })).toBeInTheDocument())

    // First page renders only PAGE_SIZE (50) data rows + the header row.
    expect(getAllByRole('row')).toHaveLength(51)
    expect(queryByRole('gridcell', { name: 'C051' })).not.toBeInTheDocument()

    fireEvent.click(getByRole('button', { name: 'Next' }))
    await waitFor(() => expect(getByRole('gridcell', { name: 'C051' })).toBeInTheDocument())
    expect(queryByRole('gridcell', { name: 'C001' })).not.toBeInTheDocument()

    unmount()
  })

  it('exports the rows as CSV and neutralizes formula injection', async () => {
    getJson.mockImplementation((path: string) =>
      path === '/getAllCustomers'
        ? Promise.resolve([{ customer: { id: 1, name: '=DANGER()', active: true, global: false, teams: [] } }])
        : Promise.resolve([]),
    )
    let blob: Blob | undefined
    vi.spyOn(URL, 'createObjectURL').mockImplementation((b) => {
      blob = b as Blob

      return 'blob:x'
    })
    vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {})
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})

    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: '=DANGER()' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Export CSV' }))
    expect(click).toHaveBeenCalled()
    const text = await blob!.text()
    // Leading '=' is neutralized with an apostrophe so spreadsheets won't run it.
    expect(text).toContain("'=DANGER()")

    unmount()
  })
})

describe('Admin list — row selection & bulk actions', () => {
  it('select-all selects every filtered row and shows the count', async () => {
    getJson.mockImplementation((path: string) =>
      path === '/getAllCustomers'
        ? Promise.resolve([
            { customer: { id: 1, name: 'ACME', active: true, global: false, teams: [] } },
            { customer: { id: 2, name: 'Globex', active: true, global: false, teams: [] } },
          ])
        : Promise.resolve([]),
    )
    const { getByRole, getByText, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    fireEvent.click(getByRole('checkbox', { name: 'Select all rows' }))
    expect(getByRole('checkbox', { name: 'Select ACME' })).toBeChecked()
    expect(getByRole('checkbox', { name: 'Select Globex' })).toBeChecked()
    expect(getByText('2 selected')).toBeInTheDocument()

    unmount()
  })

  it('bulk-deactivates the selected rows (whole-entity save with active=false)', async () => {
    mockEndpoints()
    postJson.mockResolvedValue([])
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    fireEvent.click(getByRole('checkbox', { name: 'Select ACME' }))
    fireEvent.click(getByRole('button', { name: 'Deactivate' }))

    await waitFor(() =>
      expect(postJson).toHaveBeenCalledWith('/customer/save', expect.objectContaining({ id: 1, active: false })),
    )
    unmount()
  })

  it('bulk-deletes the selected rows after confirm', async () => {
    mockEndpoints()
    postJson.mockResolvedValue(null)
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    fireEvent.click(getByRole('checkbox', { name: 'Select ACME' }))
    // Scope to the bulk bar — the row also has its own "Delete" action button.
    const bulkBar = getByRole('region', { name: 'Bulk actions' })
    fireEvent.click(within(bulkBar).getByRole('button', { name: 'Delete' }))

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/customer/delete', { id: 1 }))
    unmount()
  })

  it('on a partial bulk failure keeps the failed row selected and shows the error', async () => {
    getJson.mockImplementation((path: string) =>
      path === '/getAllCustomers'
        ? Promise.resolve([
            { customer: { id: 1, name: 'ACME', active: true, global: false, teams: [] } },
            { customer: { id: 2, name: 'Globex', active: true, global: false, teams: [] } },
          ])
        : Promise.resolve([]),
    )
    let calls = 0
    postJson.mockImplementation((path: string) => {
      if (path === '/customer/save') {
        calls += 1

        return calls === 1 ? Promise.resolve([]) : Promise.reject(new ApiError(500, 'boom'))
      }

      return Promise.resolve([])
    })
    const { getByRole, getByText, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    fireEvent.click(getByRole('checkbox', { name: 'Select all rows' }))
    fireEvent.click(getByRole('button', { name: 'Deactivate' }))

    // ACME (1st) succeeded → deselected; Globex (2nd) failed → stays selected.
    await waitFor(() => expect(getByRole('alert')).toBeInTheDocument())
    expect(getByText('1 selected')).toBeInTheDocument()
    expect(getByRole('checkbox', { name: 'Select Globex' })).toBeChecked()

    unmount()
  })
})

describe('Admin stale saves (#1134)', () => {
  // Lists customer ACME at `version`; the list answers whatever `listed` holds
  // when it is (re)fetched.
  function mockCustomerAt(version: number): { list: (next: number, name?: string) => void } {
    mockEndpoints()
    let listed = version
    let listedName = 'ACME'
    const others = getJson.getMockImplementation() as (path: string) => Promise<unknown>
    getJson.mockImplementation((path: string) =>
      (path === '/getAllCustomers'
        ? Promise.resolve([{ customer: { id: 1, name: listedName, active: true, global: false, teams: [2], version: listed } }])
        : others(path)))

    return { list: (next: number, name = listedName) => { listed = next; listedName = name } }
  }

  async function editAcmeName(getByRole: (role: string, options: { name: string }) => HTMLElement, from: string, to: string): Promise<void> {
    const cell = getByRole('gridcell', { name: from })
    cell.focus()
    fireEvent.keyDown(cell, { key: 'Enter' })
    const editor = (await screen.findByRole('textbox')) as HTMLInputElement
    fireEvent.input(editor, { target: { value: to } })
    fireEvent.keyDown(editor, { key: 'Enter' })
  }

  const conflict = (): ApiError => new ApiError(409, 'This record was changed since you opened it.')
  const savedNames = (): unknown[] => postJson.mock.calls.filter(([path]) => path === '/customer/save').map(([, payload]) => payload)

  it('an inline save names the version of the row it was edited from', async () => {
    mockCustomerAt(3)
    postJson.mockResolvedValue({ 0: 1, 1: 'ACME2', 2: true, 3: false, 4: [2], version: 4 })
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    await editAcmeName(getByRole, 'ACME', 'ACME2')

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/customer/save', expect.objectContaining({ id: 1, name: 'ACME2', version: 3 })))
    unmount()
  })

  it('a delete names the version of the row it was listed with (#1159)', async () => {
    mockCustomerAt(3)
    postJson.mockResolvedValue({ success: true })
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Delete: ACME' }))

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/customer/delete', { id: 1, version: 3 }))
    unmount()
  })

  it('a bulk delete names the version of each row it was listed with (#1159)', async () => {
    mockCustomerAt(3)
    postJson.mockResolvedValue({ success: true })
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    fireEvent.click(getByRole('checkbox', { name: 'Select ACME' }))
    fireEvent.click(within(getByRole('region', { name: 'Bulk actions' })).getByRole('button', { name: 'Delete' }))

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/customer/delete', { id: 1, version: 3 }))
    unmount()
  })

  it('a delete after the row\'s own save names the version that save answered (#1159)', async () => {
    mockCustomerAt(3)
    postJson.mockResolvedValueOnce({ 0: 1, 1: 'ACME2', 2: true, 3: false, 4: [2], version: 4 }).mockResolvedValue({ success: true })
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())
    await editAcmeName(getByRole, 'ACME', 'ACME2')
    await waitFor(() => expect(postJson).toHaveBeenCalledTimes(1))

    fireEvent.click(getByRole('button', { name: /^Delete: / }))

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/customer/delete', { id: 1, version: 4 }))
    unmount()
  })

  it('a delete refused as stale shows the refusal and lists the row as the other admin saved it (#1159)', async () => {
    const customer = mockCustomerAt(3)
    postJson.mockImplementation(() => {
      customer.list(4, 'ACME B')

      return Promise.reject(conflict())
    })
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Delete: ACME' }))

    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME B' })).toBeInTheDocument())
    expect(await screen.findByRole('alert')).toHaveTextContent('This record was changed since you opened it.')
    unmount()
  })

  it('a later save names the version the earlier save answered while the list still shows the older one', async () => {
    const customer = mockCustomerAt(3)
    postJson.mockImplementationOnce(() => {
      customer.list(3, 'ACME2') // the refetch shows the save, at the version it had before

      return Promise.resolve({ 0: 1, version: 4 })
    }).mockResolvedValue({ 0: 1, version: 5 })
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    await editAcmeName(getByRole, 'ACME', 'ACME2')
    await waitFor(() => expect(savedNames()).toHaveLength(1))
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME2' })).toBeInTheDocument())
    await editAcmeName(getByRole, 'ACME2', 'ACME3')

    await waitFor(() => expect(savedNames()).toHaveLength(2))
    expect(savedNames()[1]).toMatchObject({ name: 'ACME3', version: 4 })
    unmount()
  })

  it('a refused inline save fails the row, fetches the list again, and its retry does not take the newer version', async () => {
    const customer = mockCustomerAt(3)
    postJson.mockImplementation(() => {
      customer.list(7) // another admin saved meanwhile

      return Promise.reject(conflict())
    })
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())
    const listFetches = (): number => getJson.mock.calls.filter(([path]) => path === '/getAllCustomers').length
    const fetchedBefore = listFetches()

    await editAcmeName(getByRole, 'ACME', 'ACME2')

    await waitFor(() => expect(getByRole('alert')).toHaveTextContent('This record was changed since you opened it.'))
    await waitFor(() => expect(listFetches()).toBeGreaterThan(fetchedBefore))
    // The edit is kept, and a retry still names the version it was made on: the
    // server refuses it again instead of writing over the newer save.
    expect(getByRole('gridcell', { name: 'ACME2' })).toBeInTheDocument()
    fireEvent.click(getByRole('button', { name: 'Save: ACME' }))
    await waitFor(() => expect(savedNames()).toHaveLength(2))
    expect(savedNames()[1]).toMatchObject({ name: 'ACME2', version: 3 })
    unmount()
  })

  it('discarding a refused row shows it as listed, and the next edit names the listed version', async () => {
    const customer = mockCustomerAt(3)
    postJson.mockImplementationOnce(() => {
      customer.list(7)

      return Promise.reject(conflict())
    }).mockResolvedValue({ 0: 1, version: 8 })
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    await editAcmeName(getByRole, 'ACME', 'ACME2')
    await waitFor(() => expect(getByRole('alert')).toBeInTheDocument())
    fireEvent.click(getByRole('button', { name: 'Discard changes: ACME' }))
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())
    await editAcmeName(getByRole, 'ACME', 'ACME3')

    await waitFor(() => expect(savedNames()).toHaveLength(2))
    expect(savedNames()[1]).toMatchObject({ name: 'ACME3', version: 7 })
    unmount()
  })

  it('the edit dialog names the version of the row it opened from, and a refusal keeps it open with the message', async () => {
    const customer = mockCustomerAt(3)
    postJson.mockImplementation(() => {
      customer.list(7)

      return Promise.reject(conflict())
    })
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: /^Edit: / }))
    const name = (await screen.findByRole('textbox')) as HTMLInputElement
    fireEvent.input(name, { target: { value: 'ACME2' } })
    const form = name.closest('form') as HTMLFormElement
    fireEvent.submit(form)

    await waitFor(() => expect(form.querySelector('[role=alert]')).toHaveTextContent('This record was changed since you opened it.'))
    expect(savedNames()[0]).toMatchObject({ id: 1, name: 'ACME2', version: 3 })
    expect(form).toBeInTheDocument()
    unmount()
  })

  it('the edit dialog taking over a refused inline edit names the version that edit was made on', async () => {
    const customer = mockCustomerAt(3)
    postJson.mockImplementation(() => {
      customer.list(7)

      return Promise.reject(conflict())
    })
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())
    await editAcmeName(getByRole, 'ACME', 'ACME2')
    await waitFor(() => expect(getByRole('alert')).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: /^Edit: / }))
    const name = (await screen.findByRole('textbox')) as HTMLInputElement
    await waitFor(() => expect(name).toHaveValue('ACME2'))
    fireEvent.submit(name.closest('form') as HTMLFormElement)

    await waitFor(() => expect(savedNames()).toHaveLength(2))
    expect(savedNames()[1]).toMatchObject({ name: 'ACME2', version: 3 })
    unmount()
  })

  it('the edit dialog opened while the own inline save of its row runs names the version that save answered, not a newer listed one', async () => {
    const customer = mockCustomerAt(3)
    let answerInlineSave: (answer: unknown) => void = () => undefined
    postJson.mockImplementationOnce(() => new Promise((resolve) => { answerInlineSave = resolve }))
      .mockResolvedValue({ 0: 1, version: 5 })
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())
    await editAcmeName(getByRole, 'ACME', 'ACME2')
    await waitFor(() => expect(savedNames()).toHaveLength(1))

    fireEvent.click(getByRole('button', { name: /^Edit: / }))
    const name = (await screen.findByRole('textbox')) as HTMLInputElement
    // The inline save lands, and another admin saves after it: the list shows 9.
    customer.list(9, 'ACME2')
    answerInlineSave({ 0: 1, version: 4 })
    await waitFor(() => expect(getJson.mock.calls.filter(([path]) => path === '/getAllCustomers').length).toBeGreaterThan(1))
    fireEvent.input(name, { target: { value: 'ACME3' } })
    fireEvent.submit(name.closest('form') as HTMLFormElement)

    await waitFor(() => expect(savedNames()).toHaveLength(2))
    expect(savedNames()[1]).toMatchObject({ name: 'ACME3', version: 4 })
    unmount()
  })

  it('a bulk deactivation names the listed version of each row', async () => {
    mockCustomerAt(3)
    postJson.mockResolvedValue({ 0: 1, version: 4 })
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    fireEvent.click(getByRole('checkbox', { name: 'Select ACME' }))
    fireEvent.click(getByRole('button', { name: 'Deactivate' }))

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/customer/save', expect.objectContaining({ id: 1, active: false, version: 3 })))
    unmount()
  })

  it('a holiday deleted and stored again on its day is saved from its new version, not the one a save of the old one answered', async () => {
    mockEndpoints()
    let holiday: Record<string, unknown> = { id: 20260101, day: '2026-01-01', name: 'New Year', version: 1 }
    const others = getJson.getMockImplementation() as (path: string) => Promise<unknown>
    getJson.mockImplementation((path: string) => (path === '/getAllHolidays' ? Promise.resolve([{ holiday }]) : others(path)))
    postJson.mockImplementation((path: string, payload: Record<string, unknown>) => {
      if (path === '/holiday/delete') {
        // Another admin (or the iCal import) stores it again at once: version 1.
        holiday = { id: 20260101, day: '2026-01-01', name: 'New Year', version: 1 }

        return Promise.resolve({ success: true })
      }
      holiday = { id: 20260101, day: '2026-01-01', name: payload.name, version: 2 }

      return Promise.resolve({ ...holiday })
    })
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const { getByRole, unmount } = renderAdmin('/admin/holidays')
    await waitFor(() => expect(getByRole('gridcell', { name: 'New Year' })).toBeInTheDocument())

    await editAcmeName(getByRole, 'New Year', 'Neujahr')
    await waitFor(() => expect(getByRole('gridcell', { name: 'Neujahr' })).toBeInTheDocument())
    fireEvent.click(getByRole('button', { name: /^Delete: / }))
    await waitFor(() => expect(getByRole('gridcell', { name: 'New Year' })).toBeInTheDocument())
    await editAcmeName(getByRole, 'New Year', 'Neujahrstag')

    await waitFor(() => expect(postJson.mock.calls.filter(([path]) => path === '/holiday/save')).toHaveLength(2))
    expect(postJson.mock.calls.filter(([path]) => path === '/holiday/save')[1]?.[1]).toMatchObject({ name: 'Neujahrstag', version: 1 })
    unmount()
  })

  it('a save of a row listed without a version names none', async () => {
    mockEndpoints() // rows of an older server carry no version
    postJson.mockResolvedValue([1])
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

    await editAcmeName(getByRole, 'ACME', 'ACME2')

    await waitFor(() => expect(savedNames()).toHaveLength(1))
    expect(savedNames()[0]).not.toHaveProperty('version')
    unmount()
  })
})

describe('Admin status page', () => {
  it('renders the diagnostics returned by /admin/status', async () => {
    getJson.mockImplementation((path: string) =>
      path === '/admin/status'
        ? Promise.resolve({
            app: { title: 'TT', env: 'test', debug: false, locale: 'en', version: null },
            build: { revision: null, ref: null, date: null, repositoryUrl: 'https://github.com/netresearch/timetracker', commitUrl: null, refUrl: null, releasesUrl: 'https://github.com/netresearch/timetracker/releases' },
            php: { version: '8.5.0', extensions: ['intl', 'pdo_mysql'] },
            symfony: { kernel: '7.3.0' },
            packages: { 'doctrine/orm': '3.1.0' },
            database: { driver: 'mysql', platform: 'MariaDBPlatform', serverVersion: '11.4.2-MariaDB', host: 'db', port: '3306', name: 'tt' },
            subsystems: [
              { id: 'database', backend: 'MariaDBPlatform 11.4.2-MariaDB', status: 'ok', config: { driver: 'mysql', host: 'db', port: '3306', name: 'tt' }, adr: null },
              { id: 'sessions', backend: 'PHP native file handler (filesystem)', status: 'ok', config: { handler: 'files', write_lock: 'released early on read-only requests' }, adr: 'ADR-019' },
              { id: 'cache', backend: 'Database (Doctrine DBAL, table cache_items)', status: 'degraded', config: { adapter: 'doctrine_dbal', items: null }, adr: null },
            ],
            config: { ldap_host: 'ldap.example', ldap_ssl: true },
          })
        : Promise.resolve([]),
    )
    const { getByRole, getByText, unmount } = renderAdmin('/admin/status')

    await waitFor(() => expect(getByText('8.5.0')).toBeInTheDocument())
    expect(getByRole('heading', { name: 'PHP' })).toBeInTheDocument()
    // The build section renders; with no baked revision it reports a local build.
    expect(getByRole('heading', { name: 'Build' })).toBeInTheDocument()
    expect(getByText('Unknown (local build)')).toBeInTheDocument()
    // Subsystem cards: section + a Database card with its combined backend string.
    expect(getByRole('heading', { name: 'Storage & subsystems' })).toBeInTheDocument()
    expect(getByRole('heading', { name: 'Database' })).toBeInTheDocument()
    expect(getByText('MariaDBPlatform 11.4.2-MariaDB')).toBeInTheDocument()
    // The degraded cache card shows its status badge.
    expect(getByText('Degraded')).toBeInTheDocument()
    // The sessions card links its ADR.
    expect(getByText('ADR-019')).toBeInTheDocument()
    expect(getByText('intl, pdo_mysql')).toBeInTheDocument()
    // boolean config renders Yes/No, not raw true/false
    expect(getByText('Yes')).toBeInTheDocument()

    unmount()
  })

  it('shows an error message when the status request fails', async () => {
    getJson.mockImplementation((path: string) =>
      path === '/admin/status' ? Promise.reject(new ApiError(500, 'boom')) : Promise.resolve([]),
    )
    const { getByRole, unmount } = renderAdmin('/admin/status')

    await waitFor(() => expect(getByRole('alert')).toHaveTextContent(/status information/i))

    unmount()
  })

  // The Content-Security-Policy lets the page ask the application only, and no unit test
  // sees that header: e2e/admin/status-update-check.spec.ts covers it.
  describe('update check', () => {
    const repo = 'https://github.com/lufox-digital/timetracker'
    const mountWithUpdate = (update: () => Promise<unknown>) => {
      getJson.mockImplementation((path: string) => {
        if (path === '/admin/status/update') return update()
        if (path !== '/admin/status') return Promise.resolve([])
        return Promise.resolve({
          app: { title: 'TT', env: 'prod', debug: false, locale: 'en', version: '5.0.0' },
          build: { revision: 'oldcommitsha000', ref: 'main', date: '2026-06-25T00:00:00Z', repositoryUrl: repo, commitUrl: `${repo}/commit/oldcommitsha000`, refUrl: `${repo}/tree/main`, releasesUrl: `${repo}/releases` },
          php: { version: '8.5.0', extensions: [] },
          symfony: { kernel: '7.3.0' },
          packages: {},
          database: { driver: 'mysql', platform: 'MariaDBPlatform', serverVersion: '11', host: 'db', port: '3306', name: 'tt' },
          subsystems: [],
          config: {},
        })
      })
      return renderAdmin('/admin/status')
    }

    it('names the number of commits and links the changes', async () => {
      const { getByRole, getByText, unmount } = mountWithUpdate(() => Promise.resolve({ state: 'behind', behind: 3 }))

      await waitFor(() => expect(getByText('Update available (3 commits behind)')).toBeInTheDocument())
      expect(getByRole('link', { name: 'View changes' })).toHaveAttribute('href', `${repo}/compare/oldcommitsha000...main`)

      unmount()
    })

    it('says that it checks until the answer is there', async () => {
      const { getByText, unmount } = mountWithUpdate(() => new Promise(() => {}))

      await waitFor(() => expect(getByText('Checking for updates…')).toBeInTheDocument())

      unmount()
    })

    it.each([
      ['the newest build', () => Promise.resolve({ state: 'current', behind: null }), 'Up to date'],
      ['a commit that GitHub does not know', () => Promise.resolve({ state: 'unknown', behind: null }), 'Unknown (local build)'],
      ['a server without internet', () => Promise.resolve({ state: 'unavailable', behind: null }), 'Could not check for updates'],
      ['a failed request', () => Promise.reject(new ApiError(500, 'boom')), 'Could not check for updates'],
    ])('tells the result for %s', async (_case, update, text) => {
      const { getByText, queryByRole, unmount } = mountWithUpdate(update)

      await waitFor(() => expect(getByText(text)).toBeInTheDocument())
      expect(queryByRole('link', { name: 'View changes' })).toBeNull()

      unmount()
    })
  })

  it('select-all picks only the current page, then offers selecting all matches (#6)', async () => {
    // 51 users → two pages of 50. Selecting the header checkbox must pick only
    // the visible page, with an explicit opt-in to select the whole filtered set.
    const users = Array.from({ length: 51 }, (_unused, i) => ({
      user: { id: i + 1, username: `user${String(i + 1).padStart(2, '0')}`, abbr: '', type: 'DEV', active: true, teams: [] },
    }))
    getJson.mockImplementation((path: string) => (path === '/getAllUsers' ? Promise.resolve(users) : Promise.resolve([])))
    const { container, getByRole, getByText, queryByText, unmount } = renderAdmin('/admin/users')
    await waitFor(() => expect(getByText('user01')).toBeInTheDocument())

    const selectAll = getByRole('checkbox', { name: 'Select all rows' }) as HTMLInputElement
    selectAll.checked = true
    fireEvent.input(selectAll)
    // Only the 50-row page is selected — not all 51 across pages.
    await waitFor(() => expect(getByText('50 selected')).toBeInTheDocument())
    // The bulk bar lives INSIDE the toolbar (inline), so it doesn't push the table down.
    expect(container.querySelector('.admin-crud-toolbar .admin-bulk-bar')).not.toBeNull()

    // Opting in selects the whole filtered set; the offer then disappears.
    fireEvent.click(getByText('Select all 51'))
    await waitFor(() => expect(getByText('51 selected')).toBeInTheDocument())
    expect(queryByText('Select all 51')).toBeNull()

    unmount()
  })

  it('imports holidays from an iCal URL and refreshes the list', async () => {
    mockEndpoints()
    postMultipart.mockResolvedValue(JSON.stringify({ success: true, imported: 3, updated: 1, total: 4 }))

    const { getByRole, getByText, unmount } = renderAdmin('/admin/holidays')
    await waitFor(() => expect(getByText('New Year')).toBeInTheDocument())

    // The Import button only exists because the holidays descriptor declares importAction.
    fireEvent.click(getByRole('button', { name: 'Import iCal' }))

    // The dialog is portalled to document.body (Ark UI) — query via screen.
    const url = (await screen.findByRole('textbox', { name: 'iCal feed URL' })) as HTMLInputElement
    fireEvent.input(url, { target: { value: 'https://example.com/holidays.ics' } })
    fireEvent.submit(url.closest('form') as HTMLFormElement)

    await waitFor(() => expect(postMultipart).toHaveBeenCalledWith('/holiday/import-ical', expect.any(FormData)))
    const sentForm = postMultipart.mock.calls[0]?.[1] as FormData
    expect(sentForm.get('url')).toBe('https://example.com/holidays.ics')
    // The success notice reports the counts from the response.
    await waitFor(() => expect(getByText('3 added, 1 updated.')).toBeInTheDocument())

    unmount()
  })

  it('blocks the holiday import when neither URL nor file is given', async () => {
    mockEndpoints()

    const { getByRole, getByText, unmount } = renderAdmin('/admin/holidays')
    await waitFor(() => expect(getByText('New Year')).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: 'Import iCal' }))
    const url = (await screen.findByRole('textbox', { name: 'iCal feed URL' })) as HTMLInputElement
    fireEvent.submit(url.closest('form') as HTMLFormElement)

    await waitFor(() => expect(screen.getByText('Enter a feed URL or choose an .ics file.')).toBeInTheDocument())
    expect(postMultipart).not.toHaveBeenCalled()

    unmount()
  })
})

describe('Admin ticket-system sync configuration', () => {
  it('exposes the sync-default-activity select with source options', async () => {
    mockEndpoints()
    const { getByRole, unmount } = renderAdmin('/admin/ticketsystems')
    await waitFor(() => expect(getByRole('gridcell', { name: 'Jira' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: /^Edit: / }))
    const dialog = await screen.findByRole('dialog')

    // The sync-default-activity select is populated from the activities source (Dev).
    const syncActivity = within(dialog).getByRole('combobox', { name: 'Sync default activity' })
    expect(within(syncActivity).getByRole('option', { name: 'Dev' })).toBeInTheDocument()

    unmount()
  })

  it('saves the ticketsystem sync config as syncDefaultActivityId', async () => {
    mockEndpoints()
    postJson.mockResolvedValue({ success: true })
    const { getByRole, unmount } = renderAdmin('/admin/ticketsystems')
    await waitFor(() => expect(getByRole('gridcell', { name: 'Jira' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: /^Edit: / }))
    const dialog = await screen.findByRole('dialog')

    fireEvent.input(within(dialog).getByRole('combobox', { name: 'Sync default activity' }), { target: { value: '5' } })
    fireEvent.submit(dialog.querySelector('form') as HTMLFormElement)

    // The camelCase DTO field name (TicketSystemSaveDto) travels, not the form's snake key.
    await waitFor(() =>
      expect(postJson).toHaveBeenCalledWith('/ticketsystem/save', expect.objectContaining({ syncDefaultActivityId: 5 })),
    )

    unmount()
  })

  it('clears the sync config to null when the "— none —" option is chosen', async () => {
    // A ticket system that already has a sync activity assigned; clearing the
    // select must emit null (not 0) so the backend SET NULLs the relation.
    getJson.mockImplementation((path: string) => {
      switch (path) {
        case '/getTicketSystems':
          return Promise.resolve([{ ticketSystem: { id: 6, name: 'Jira', type: 'JIRA', bookTime: true, url: 'https://x', syncDefaultActivity: 5, sync_default_activity: 5 } }])
        case '/getActivities':
          return Promise.resolve([{ activity: { id: 5, name: 'Dev', needsTicket: false, factor: 1 } }])
        default:
          return Promise.resolve([])
      }
    })
    postJson.mockResolvedValue({ success: true })
    const { getByRole, unmount } = renderAdmin('/admin/ticketsystems')
    await waitFor(() => expect(getByRole('gridcell', { name: 'Jira' })).toBeInTheDocument())

    fireEvent.click(getByRole('button', { name: /^Edit: / }))
    const dialog = await screen.findByRole('dialog')

    // Pre-seeded from the row, then cleared via the "—" option (value 0).
    const syncActivity = within(dialog).getByRole('combobox', { name: 'Sync default activity' }) as HTMLSelectElement
    expect(syncActivity.value).toBe('5')
    fireEvent.input(syncActivity, { target: { value: '0' } })
    fireEvent.submit(dialog.querySelector('form') as HTMLFormElement)

    await waitFor(() =>
      expect(postJson).toHaveBeenCalledWith('/ticketsystem/save', expect.objectContaining({ syncDefaultActivityId: null })),
    )

    unmount()
  })
})

// #1091: a help button rendered INSIDE a field's <label> was the label's first
// labelable descendant, so the label named the button and left the field's own
// control without a name. Every field of every generic admin dialog must carry
// exactly its label text as accessible name, and its help button must stay
// reachable on its own.
describe('Admin dialog field names', () => {
  const controlOf = (dialog: HTMLElement, field: FieldDef): HTMLElement => {
    const name = field.label()
    switch (field.type) {
      case 'checkbox': return within(dialog).getByRole('checkbox', { name })
      case 'multiselect': return within(dialog).getByRole('group', { name })
      case 'select': return within(dialog).getByRole('combobox', { name })
      // A text input with inputmode="decimal" (#1075), so its role is textbox.
      case 'number': return within(dialog).getByRole('textbox', { name })
      case 'password': return dialog.querySelector('input[type="password"]') as HTMLElement
      default: return within(dialog).getByRole('textbox', { name })
    }
  }

  const expectNamedByLabel = (dialog: HTMLElement, field: FieldDef): void => {
    const control = controlOf(dialog, field)
    expect(control).toHaveAccessibleName(field.label())
    if (field.help !== undefined) {
      expect(within(dialog).getByRole('button', { name: field.help() })).toBeInTheDocument()
    }
  }

  const cases = adminEntities()
    .filter((entity) => entity.formBody === undefined)
    .flatMap((entity) => entity.fields.map((field) => [entity.key, field.name, field] as const))

  it.each(cases)('%s.%s is named by its label alone', async (key, _name, field) => {
    mockEndpoints()
    const { getByRole, unmount } = renderAdmin(`/admin/${key}`)
    await waitFor(() => expect(getByRole('button', { name: 'Add' })).toBeInTheDocument())
    fireEvent.click(getByRole('button', { name: 'Add' }))

    expectNamedByLabel(await screen.findByRole('dialog'), field)

    unmount()
  })

  // The entities above give only select, password, text and number fields a
  // help button; this descriptor gives one to every field type.
  it('names every field type by its label when it carries a help button', async () => {
    getJson.mockResolvedValue([])
    const types: FieldDef['type'][] = ['text', 'password', 'number', 'checkbox', 'date', 'select', 'multiselect', 'textarea']
    const fields: FieldDef[] = types.map((type) => ({
      name: `f_${type}`,
      label: () => `Label ${type}`,
      type,
      help: () => `Help ${type}`,
      ...(type === 'select' || type === 'multiselect' ? { staticOptions: [{ value: 1, label: () => 'One' }] } : {}),
    }))
    const descriptor: EntityDescriptor = {
      key: 'synthetic',
      title: () => 'Synthetic',
      listEndpoint: '/getSynthetic',
      rowKey: 'synthetic',
      saveEndpoint: '/synthetic/save',
      deleteEndpoint: '/synthetic/delete',
      columns: [{ key: 'f_text', label: () => 'Label text' }],
      fields,
      rowLabel: () => '',
      toForm: () => ({}),
      toPayload: (values) => values,
    }
    const { getByRole, unmount } = renderWithProviders(() => <AdminCrudShell descriptor={descriptor} options={() => []} />)
    await waitFor(() => expect(getByRole('button', { name: 'Add' })).toBeInTheDocument())
    fireEvent.click(getByRole('button', { name: 'Add' }))
    const dialog = await screen.findByRole('dialog')

    for (const field of fields) {
      expectNamedByLabel(dialog, field)
    }

    unmount()
  })
})

// #1096: a row whose save fails as the grid is left is named on the next page by
// what the user typed, not by the value the list still holds.
describe('Admin grid leave notice', () => {
  for (const [typed, named] of [['ACME2', 'ACME2'], ['', '#1']] as const) {
    it(`names a row edited to "${typed}" as "${named}" when its save fails after the grid is left`, async () => {
      dismissGridLeaveNotices()
      mockEndpoints()
      postJson.mockRejectedValue(new ApiError(422, 'nope'))
      const { getByRole, unmount } = renderAdmin()
      await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())

      await commitCellEdit(getByRole('gridcell', { name: 'ACME' }), typed)
      unmount()

      await waitFor(() => expect(gridLeaveNotices()).toEqual([`Changes to ${named} were not saved: nope`]))
      dismissGridLeaveNotices()
    })
  }
})

describe('Admin while a bulk action or import runs', () => {
  it('keeps the bulk Deactivate button focusable and ignores a second click', async () => {
    mockEndpoints()
    postJson.mockReturnValue(never())
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())
    fireEvent.click(getByRole('checkbox', { name: 'Select ACME' }))
    const deactivate = getByRole('button', { name: 'Deactivate' })
    fireEvent.click(deactivate)

    await waitFor(() => expectBusyButtonKeepsFocus(deactivate))
    fireEvent.click(deactivate)
    expect(postJson).toHaveBeenCalledTimes(1)
    unmount()
  })

  it('keeps the bulk Delete button focusable and asks no second confirm', async () => {
    mockEndpoints()
    postJson.mockReturnValue(never())
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
    const { getByRole, unmount } = renderAdmin()
    await waitFor(() => expect(getByRole('gridcell', { name: 'ACME' })).toBeInTheDocument())
    fireEvent.click(getByRole('checkbox', { name: 'Select ACME' }))
    const remove = within(getByRole('region', { name: 'Bulk actions' })).getByRole('button', { name: 'Delete' })
    fireEvent.click(remove)

    await waitFor(() => expectBusyButtonKeepsFocus(remove))
    fireEvent.click(remove)
    expect(confirm).toHaveBeenCalledTimes(1)
    expect(postJson).toHaveBeenCalledTimes(1)
    unmount()
  })

  it('keeps the iCal import button focusable and ignores a second submit', async () => {
    mockEndpoints()
    postMultipart.mockReturnValue(never())
    const { getByRole, getByText, unmount } = renderAdmin('/admin/holidays')
    await waitFor(() => expect(getByText('New Year')).toBeInTheDocument())
    fireEvent.click(getByRole('button', { name: 'Import iCal' }))
    const url = (await screen.findByRole('textbox', { name: 'iCal feed URL' })) as HTMLInputElement
    fireEvent.input(url, { target: { value: 'https://example.com/holidays.ics' } })
    const form = url.closest('form') as HTMLFormElement
    const submit = form.querySelector('button[type="submit"]') as HTMLButtonElement
    fireEvent.submit(form)

    await waitFor(() => expectBusyButtonKeepsFocus(submit))
    fireEvent.submit(form)
    expect(postMultipart).toHaveBeenCalledTimes(1)
    unmount()
  })
})

describe('adminSectionTitle', () => {
  const first = () => adminEntities()[0]!.title()

  it('falls back to the first entity for a missing or unknown key', () => {
    expect(adminSectionTitle(undefined)).toBe(first())
    expect(adminSectionTitle('no-such-section')).toBe(first())
  })

  it('names each non-entity page by its sub-nav label', () => {
    expect(adminSectionTitle('status')).toBe(m.admin_status())
    expect(adminSectionTitle('worklog-sync')).toBe(m.worklogsync_admin_title())
    expect(adminSectionTitle('project-import')).toBe(m.projectimport_admin_title())
    expect(adminSectionTitle('personio-employee-match')).toBe(m.personiomatch_admin_title())
  })

  it('names an entity by its title', () => {
    const users = adminEntities().find((entity) => entity.key === 'users')!
    expect(adminSectionTitle('users')).toBe(users.title())
  })

  // The key comes straight from the URL (/ui/admin/<key>).
  it.each(['valueOf', 'hasOwnProperty', '__proto__', 'constructor', 'toString'])('treats the inherited name %s as an unknown key', (key) => {
    expect(adminSectionTitle(key)).toBe(first())
  })
})
