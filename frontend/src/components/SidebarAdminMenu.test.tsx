/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { cleanup, fireEvent, waitFor } from '@solidjs/testing-library'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'

import { adminEntities } from '../admin/entities'
import { ADMIN_PAGES } from '../admin/pages'
import type { AppConfig } from '../config'
import { renderWithProviders } from '../test/renderWithProviders'
import { SidebarAdminMenu } from './SidebarAdminMenu'

const appConfigStub: AppConfig = {
  locale: 'de', userId: 1, userName: 'x', appTitle: 'TT', roles: ['ROLE_ADMIN'],
  showEmptyLine: false, suggestTime: false, showFuture: false, minEntryDuration: 5, personioSyncEnabled: false, personioConfigured: false, billableExportEnabled: false, logoutUrl: '/logout',
  csrfToken: '', loginPath: '/login', totpEnabled: false, localAccount: true,
  twoFactorRequired: false, hasTwoFactor: false,
}

let slot: HTMLElement

beforeEach(() => {
  window.APP_CONFIG = { ...appConfigStub }
  // The shared Twig header renders this slot; the menu portals into it.
  slot = document.createElement('div')
  slot.id = 'sidebar-admin-slot'
  document.body.append(slot)
})
afterEach(() => {
  cleanup()
  slot.remove()
})

async function mountAt(path: string): Promise<void> {
  renderWithProviders(undefined, { route: { initialPath: path, path: '/admin/:entity?', component: SidebarAdminMenu } })
  await waitFor(() => expect(slot.querySelector('.sidebar-admin-menu')).not.toBeNull())
}

const pageLink = (key: string): HTMLAnchorElement | null =>
  slot.querySelector<HTMLAnchorElement>(`a.sidebar-admin-link[href="/ui/admin/${key}"]`)

describe('SidebarAdminMenu', () => {
  it('links every non-entity Admin page, with its title, after the entities', async () => {
    await mountAt('/admin/status')
    const pages = [...ADMIN_PAGES]
    expect(pages.length).toBeGreaterThan(0)
    for (const [key, page] of pages) {
      const link = pageLink(key)
      expect(link, `no sidebar entry for the admin page "${key}"`).not.toBeNull()
      expect(link!.textContent).toBe(page.title())
    }
    // The pages close the list, in the list's order.
    const hrefs = Array.from(slot.querySelectorAll('a.sidebar-admin-link'), (a) => a.getAttribute('href'))
    expect(hrefs.slice(-pages.length)).toEqual(pages.map(([key]) => `/ui/admin/${key}`))
  })

  it('gives every sidebar entry, entity or page, its own icon, not the fallback dot', async () => {
    await mountAt('/admin/status')
    const links = Array.from(slot.querySelectorAll<HTMLAnchorElement>('a.sidebar-admin-link'))
    const keys = links.map((link) => link.getAttribute('href')!.replace('/ui/admin/', ''))
    // Every entity of the admin area and every page of the list is checked.
    for (const entity of adminEntities()) expect(keys).toContain(entity.key)
    for (const [key] of ADMIN_PAGES) expect(keys).toContain(key)
    for (const [index, link] of links.entries()) {
      const shapes = link.querySelectorAll('svg.sidebar-admin-ico > *')
      const fallbackOnly = shapes.length === 1 && shapes[0]!.tagName === 'circle' && shapes[0]!.getAttribute('r') === '3'
      expect(fallbackOnly, `the sidebar entry "${keys[index]}" has no icon in ADMIN_ICON`).toBe(false)
    }
  })

  it('marks only the current page, and moves the mark on a client-side click', async () => {
    await mountAt('/admin/status')
    expect(pageLink('status')!.getAttribute('aria-current')).toBe('page')
    expect(pageLink('status')!.closest('li')!.classList.contains('is-active')).toBe(true)
    // fireEvent returns false when the handler called preventDefault: no page load.
    expect(fireEvent.click(pageLink('personio-employee-match')!)).toBe(false)
    await waitFor(() => expect(pageLink('personio-employee-match')!.getAttribute('aria-current')).toBe('page'))
    expect(slot.querySelectorAll('[aria-current="page"]')).toHaveLength(1)
    expect(slot.querySelectorAll('li.is-active')).toHaveLength(1)
  })
})
