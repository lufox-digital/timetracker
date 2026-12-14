/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { useLocation, useNavigate, useParams } from '@solidjs/router'
import { createEffect, For, Match, Show, Switch } from 'solid-js'

import { adminEntities } from '../admin/entities'
import { useOptionSources } from '../admin/options'
import { AdminCrudShell } from '../components/AdminCrudShell'
import { activeNavLink } from '../header'
import { m } from '../paraglide/messages.js'
import AdminStatus from './AdminStatus'
import PersonioEmployeeMatch from './PersonioEmployeeMatch'
import ProjectImport from './ProjectImport'
import WorklogSync from './WorklogSync'

// Non-CRUD sub-pages shown alongside the entity tabs: read-only diagnostics, the
// worklog-sync area, the project-import review and the Personio employee match.
// Their keys are distinct from any entity key.
const STATUS_KEY = 'status'
const WORKLOG_SYNC_KEY = 'worklog-sync'
const PROJECT_IMPORT_KEY = 'project-import'
const PERSONIO_MATCH_KEY = 'personio-employee-match'

// The one list of those pages: the sub-nav, the active key and the document
// title all read it. A Map, because the key comes from the URL and a plain
// object would also answer "constructor" or "hasOwnProperty" from its prototype.
// The Personio match has no sub-nav button; the sidebar admin menu links to it.
const ADMIN_PAGES = new Map<string, { title: () => string; inSubNav: boolean }>([
  [STATUS_KEY, { title: m.admin_status, inSubNav: true }],
  [WORKLOG_SYNC_KEY, { title: m.worklogsync_admin_title, inSubNav: true }],
  [PROJECT_IMPORT_KEY, { title: m.projectimport_admin_title, inSubNav: true }],
  [PERSONIO_MATCH_KEY, { title: m.personiomatch_admin_title, inSubNav: false }],
])
const SUB_NAV_PAGES = [...ADMIN_PAGES].filter(([, page]) => page.inSubNav)

/** The label of an Admin section (the :entity segment), as its sub-nav shows it;
 *  an unknown or missing key falls back to the first entity, like the page does. */
export function adminSectionTitle(key: string | undefined): string {
  const page = key === undefined ? undefined : ADMIN_PAGES.get(key)
  if (page !== undefined) {
    return page.title()
  }
  const entities = adminEntities()

  return (entities.find((entity) => entity.key === key) ?? entities[0]!).title()
}

// Remembers the entity the Admin URL last selected. When a page-level modal
// (e.g. /ui/help) opens over Admin, App.tsx re-renders Admin as the modal's
// background — but the live route is the modal's, so useParams() no longer
// carries the :entity segment. The background falls back to this so the (dimmed)
// backdrop keeps its tab instead of flashing to the first entity.
let lastAdminEntity: string | undefined

export default function Admin() {
  const entities = adminEntities()
  const params = useParams()
  const location = useLocation()
  const navigate = useNavigate()
  const { lookup } = useOptionSources()

  // True when Admin is the live route; false when it's a modal's background page.
  const onAdminRoute = () => location.pathname.replace(/^\/ui/, '').startsWith('/admin')
  // While Admin is the live route the URL segment is authoritative (and is
  // recorded); as a background it falls back to the last recorded segment.
  createEffect(() => {
    if (onAdminRoute()) {
      lastAdminEntity = params.entity
    }
  })
  const activeKey = () => {
    const key = params.entity ?? (onAdminRoute() ? undefined : lastAdminEntity)
    if (key !== undefined && ADMIN_PAGES.has(key)) {
      return key
    }

    return entities.find((entity) => entity.key === key)?.key ?? entities[0]!.key
  }
  const descriptorFor = (key: string) => entities.find((entity) => entity.key === key) ?? entities[0]!

  return (
    <section class="admin-page">

      {/* The entity switcher is part of the page's vertical keyboard chain
          (sub-nav ↔ search ↔ table): Left/Right/Home/End move between entities,
          ArrowDown hands focus down to the search field so the chain is
          bidirectional and never traps. Enter/Space (native button) switches. */}
      <nav
        class="admin-subnav"
        aria-label={m.admin_title()}
        onKeyDown={(event) => {
          const links = Array.from(event.currentTarget.querySelectorAll<HTMLButtonElement>('.admin-subnav-link'))
          const i = links.indexOf(document.activeElement as HTMLButtonElement)
          if (event.key === 'ArrowDown') {
            // Stop the event reaching the global handler (same delegated target),
            // which would otherwise see focus now on the search field and bounce
            // it straight on into the grid, skipping the search step.
            event.preventDefault()
            event.stopImmediatePropagation()
            document.querySelector<HTMLElement>('.admin-filter')?.focus()
          } else if (event.key === 'ArrowUp') {
            // Continue the chain upward to the active main navigation item
            // (activeNavLink skips links folded into the closed "More" menu, so
            // ArrowUp never dead-ends on a hidden element).
            event.preventDefault()
            activeNavLink()?.focus()
          } else if (event.key === 'ArrowRight') {
            event.preventDefault()
            links[Math.min(links.length - 1, i + 1)]?.focus()
          } else if (event.key === 'ArrowLeft') {
            event.preventDefault()
            links[Math.max(0, i - 1)]?.focus()
          } else if (event.key === 'Home') {
            event.preventDefault()
            links[0]?.focus()
          } else if (event.key === 'End') {
            event.preventDefault()
            links.at(-1)?.focus()
          }
        }}
      >
        <For each={entities}>
          {(entity) => (
            <button
              type="button"
              class="admin-subnav-link"
              classList={{ 'is-active': entity.key === activeKey() }}
              aria-current={entity.key === activeKey() ? 'page' : undefined}
              onClick={() => navigate(`/admin/${entity.key}`)}
            >
              {entity.title()}
            </button>
          )}
        </For>
        <For each={SUB_NAV_PAGES}>
          {([key, page]) => (
            <button
              type="button"
              class="admin-subnav-link"
              classList={{ 'is-active': activeKey() === key }}
              aria-current={activeKey() === key ? 'page' : undefined}
              onClick={() => navigate(`/admin/${key}`)}
            >
              {page.title()}
            </button>
          )}
        </For>
      </nav>

      {/* keyed on the active entity so the shell remounts on switch — its sort,
          filter and any open edit form reset instead of bleeding across
          entities (and binding an open form to the wrong save endpoint). Each
          mount gets the descriptor of the key it was made for: a save that
          finishes after the switch (or the shell's save of an unsaved row on
          unmount) must post to that entity, not the one shown now (#1116). */}
      <Switch fallback={
        <Show when={activeKey()} keyed>
          {(key) => <AdminCrudShell descriptor={descriptorFor(key)} options={lookup} />}
        </Show>
      }>
        <Match when={activeKey() === STATUS_KEY}>
          <AdminStatus />
        </Match>
        <Match when={activeKey() === WORKLOG_SYNC_KEY}>
          <WorklogSync />
        </Match>
        <Match when={activeKey() === PROJECT_IMPORT_KEY}>
          <ProjectImport />
        </Match>
        <Match when={activeKey() === PERSONIO_MATCH_KEY}>
          <PersonioEmployeeMatch />
        </Match>
      </Switch>
    </section>
  )
}
