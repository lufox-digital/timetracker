/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { m } from '../paraglide/messages.js'

// Non-CRUD Administration pages shown alongside the entity tabs: how the records
// relate to each other, read-only diagnostics, the worklog-sync area, the
// project-import review and the Personio employee match. Their keys are distinct from any entity key.
export const RELATIONS_KEY = 'relations'
export const STATUS_KEY = 'status'
export const WORKLOG_SYNC_KEY = 'worklog-sync'
export const PROJECT_IMPORT_KEY = 'project-import'
export const PERSONIO_MATCH_KEY = 'personio-employee-match'

// The one list of those pages: the Admin sub-nav, the active key, the document
// title and the sidebar admin menu all read it, in this order. A Map, because the
// key comes from the URL and a plain object would also answer "constructor" or
// "hasOwnProperty" from its prototype. The Personio match has no sub-nav button;
// the sidebar admin menu links to it.
export const ADMIN_PAGES = new Map<string, { title: () => string; inSubNav: boolean }>([
  [RELATIONS_KEY, { title: m.relations_title, inSubNav: true }],
  [STATUS_KEY, { title: m.admin_status, inSubNav: true }],
  [WORKLOG_SYNC_KEY, { title: m.worklogsync_admin_title, inSubNav: true }],
  [PROJECT_IMPORT_KEY, { title: m.projectimport_admin_title, inSubNav: true }],
  [PERSONIO_MATCH_KEY, { title: m.personiomatch_admin_title, inSubNav: false }],
])
