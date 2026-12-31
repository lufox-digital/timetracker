/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { For, Show, type JSX } from 'solid-js'

import type { WorklogNotBooked } from '../api/queries'
import { m } from '../paraglide/messages.js'

/** A notice together with the entry whose save brought it: a save of an agent session sends the worklog of its human entry. */
export type ShownWorklogNotice = WorklogNotBooked & { savedId: number }

/**
 * #1251: the entry saved, but a ticket system did not take its worklog. Like
 * JiraAuthorizationNotice it stays until dismissed and is no live region: the page
 * announces {@link worklogNoticeText} through its own one, and moves focus on dismiss.
 */
export function WorklogNotBookedNotice(props: { notices: ShownWorklogNotice[]; onDismiss: () => void }): JSX.Element {
  // Two entries on the same missing ticket say the same.
  const texts = (): string[] => [...new Set(props.notices.map((notice) => worklogNoticeText([notice])))]

  return (
    <Show when={props.notices.length > 0}>
      <div class="worklog-not-booked-notice">
        <div class="worklog-not-booked-texts">
          <For each={texts()}>{(text) => <p>{text}</p>}</For>
        </div>
        <button type="button" class="link-button" onClick={() => props.onDismiss()}>
          {m.jira_auth_dismiss()}
        </button>
      </div>
    </Show>
  )
}

/** What the notices say, also to a screen reader; empty without notices. */
export function worklogNoticeText(notices: WorklogNotBooked[] | undefined): string {
  return (notices ?? []).map(({ reason, ticket, ticketSystemName }) => {
    // Empty when nothing names the ticket system; only a Jira has worklogs.
    const names = { ticket, ticketSystem: ticketSystemName || 'Jira' }
    switch (reason) {
      case 'ticket_not_found': return m.worklog_ticket_not_found(names)
      case 'ticket_kept': return m.worklog_ticket_kept(names)
      case 'worklog_left': return m.worklog_left(names)
      default: return m.worklog_not_confirmed(names)
    }
  }).join(' ')
}

/** The notices after a save of `savedId`: its answer replaces what earlier saves told about the same entries. */
export function replaceWorklogNotices(shown: ShownWorklogNotice[], savedId: number, incoming: WorklogNotBooked[] = []): ShownWorklogNotice[] {
  const settled = new Set([savedId, ...incoming.map((notice) => notice.entryId)])

  return [
    ...shown.filter((notice) => !settled.has(notice.savedId) && !settled.has(notice.entryId)),
    ...incoming.map((notice) => ({ ...notice, savedId })),
  ]
}

/** The notices without those of entries that are gone. */
export function dropWorklogNotices(shown: ShownWorklogNotice[], deletedIds: number[]): ShownWorklogNotice[] {
  return shown.filter((notice) => !deletedIds.includes(notice.entryId))
}
