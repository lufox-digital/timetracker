/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { cleanup, fireEvent, screen, waitFor, within } from '@solidjs/testing-library'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { axe } from 'vitest-axe'

import { adminEntities } from '../admin/entities'
import { conceptLabel, DELETE_RULES } from '../admin/relations'
import { getJson } from '../api/client'
import { m } from '../paraglide/messages.js'
import { renderWithProviders } from '../test/renderWithProviders'
import Admin from './Admin'

vi.mock('../api/client', async (original) => ({ ...(await original<object>()), getJson: vi.fn(() => Promise.resolve([])) }))

const renderAdmin = (path: string) =>
  renderWithProviders(undefined, { route: { initialPath: path, path: '/admin/:entity?', component: Admin } })

afterEach(cleanup)

describe('Relationships page', () => {
  it('names the needs of a page and links them', async () => {
    renderAdmin('/admin/relations')
    const table = within(await screen.findByRole('region', { name: m.relations_pages_heading() }))
    const projects = table.getByRole('rowheader', { name: m.admin_e_projects() }).closest('tr')!
    const needs = within(projects.querySelectorAll('td')[0]!)
    expect(needs.getAllByRole('link').map((link) => link.getAttribute('href'))).toEqual(
      ['/admin/customers', '/admin/ticketsystems', '/admin/users'])
  })

  it('lists contracts and passkeys as staying behind when a user is deleted', async () => {
    renderAdmin('/admin/relations')
    const table = within(await screen.findByRole('region', { name: m.relations_delete_heading() }))
    const users = table.getByRole('rowheader', { name: m.admin_e_users() }).closest('tr')!
    expect([...users.querySelectorAll('td:last-child li')].map((item) => item.textContent)).toEqual(
      [m.admin_e_contracts(), m.relations_c_passkeys()])
  })

  it('has no axe violations', async () => {
    const { container } = renderAdmin('/admin/relations')
    await screen.findByRole('img', { name: m.relations_map_caption() })
    expect(await axe(container)).toHaveNoViolations()
  })
})

describe('Relationships popover', () => {
  it('makes room for the bulk actions while rows are selected', async () => {
    vi.mocked(getJson).mockImplementation((path) => Promise.resolve(path === '/getAllTeams' ? [{ team: { id: 1, name: 'Alpha', lead_user_id: 1 } }] : []))
    renderAdmin('/admin/teams')
    const inToolbar = () => screen.queryAllByRole('button', { name: m.relations_title() }).filter((button) => button.closest('.admin-crud-toolbar') !== null)
    await waitFor(() => expect(document.querySelectorAll('.admin-table tbody input[type="checkbox"]')).toHaveLength(1))
    expect(inToolbar()).toHaveLength(1)
    fireEvent.click(document.querySelector('.admin-table tbody input[type="checkbox"]')!)
    await screen.findByRole('region', { name: m.admin_bulk_actions() })
    expect(inToolbar()).toHaveLength(0)
  })

  it.each(adminEntities().map((entity) => entity.key))('explains the relations on the page "%s"', async (key) => {
    renderAdmin(`/admin/${key}`)
    const title = adminEntities().find((entity) => entity.key === key)!.title()
    const trigger = (await screen.findAllByRole('button', { name: m.relations_title() }))
      .find((button) => button.closest('.admin-crud-toolbar') !== null)!
    fireEvent.click(trigger)

    const dialog = await screen.findByRole('dialog', { name: `${title}: ${m.relations_title()}` })
    for (const rule of DELETE_RULES.get(key as never)!.blockedBy) expect(dialog).toHaveTextContent(conceptLabel(rule.concept))
    expect(within(dialog).getByRole('link', { name: m.relations_show_all() })).toHaveAttribute('href', '/admin/relations')
  })

  it('has no axe violations, closes with Escape and returns the focus to its button', async () => {
    renderAdmin('/admin/teams')
    const trigger = (await screen.findAllByRole('button', { name: m.relations_title() }))
      .find((button) => button.closest('.admin-crud-toolbar') !== null)!
    trigger.focus()
    fireEvent.click(trigger)
    const dialog = await screen.findByRole('dialog')
    expect(await axe(dialog)).toHaveNoViolations()
    fireEvent.keyDown(dialog, { key: 'Escape' })
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull())
    await waitFor(() => expect(trigger).toHaveFocus())
  })
})
