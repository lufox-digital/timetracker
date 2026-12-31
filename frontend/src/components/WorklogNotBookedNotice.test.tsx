/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { cleanup, fireEvent, render, screen } from '@solidjs/testing-library'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { axe } from 'vitest-axe'

import type { WorklogNotBooked } from '../api/queries'
import { dropWorklogNotices, replaceWorklogNotices, WorklogNotBookedNotice, worklogNoticeText, type ShownWorklogNotice } from './WorklogNotBookedNotice'

const missing: WorklogNotBooked = { entryId: 1, reason: 'ticket_not_found', ticket: 'ABC-999', ticketSystemId: 3, ticketSystemName: 'Acme Jira' }
const failed: WorklogNotBooked = { ...missing, entryId: 2, reason: 'failed', ticket: 'ABC-2' }
const shown = (notice: WorklogNotBooked, savedId = notice.entryId): ShownWorklogNotice => ({ ...notice, savedId })

const MISSING_TEXT = 'Entry saved, but no worklog was booked: Acme Jira has no ticket ABC-999, or your account may not see it. Check the ticket number.'
const FAILED_TEXT = 'Entry saved, but the worklog for ticket ABC-2 in Acme Jira is not confirmed: the request failed, or the worklog was changed or removed there. Check the worklog there.'

afterEach(() => cleanup())

describe('WorklogNotBookedNotice (#1251)', () => {
  it('tells for each reason what happened, once per text', () => {
    const { container } = render(() => (
      <WorklogNotBookedNotice notices={[shown(missing), shown({ ...missing, entryId: 7 }), shown(failed)]} onDismiss={() => {}} />
    ))

    expect([...container.querySelectorAll('p')].map((p) => p.textContent)).toEqual([MISSING_TEXT, FAILED_TEXT])
  })

  it('tells what became of a removed ticket, also when no ticket system is named', () => {
    expect(worklogNoticeText([{ ...failed, reason: 'ticket_kept' }])).toBe('Entry saved, but it keeps ticket ABC-2 with its project and customer, because the worklog in Acme Jira could not be deleted. Try again later.')
    expect(worklogNoticeText([{ ...failed, reason: 'worklog_left', ticketSystemId: null, ticketSystemName: '' }])).toBe('Entry saved, but the worklog for the removed ticket ABC-2 stays in Jira, because TimeTracker cannot delete it there. Delete it there yourself.')
  })

  it('renders nothing without notices', () => {
    const { container } = render(() => <WorklogNotBookedNotice notices={[]} onDismiss={() => {}} />)

    expect(container.textContent).toBe('')
  })

  it('calls onDismiss from its dismiss button and is no live region of its own', () => {
    const onDismiss = vi.fn()
    render(() => <WorklogNotBookedNotice notices={[shown(missing)]} onDismiss={onDismiss} />)

    expect(document.querySelector('[role="status"], [aria-live]')).toBeNull()
    fireEvent.click(screen.getByRole('button', { name: 'Dismiss' }))

    expect(onDismiss).toHaveBeenCalledOnce()
  })

  it('has no axe violations', async () => {
    const { container } = render(() => <WorklogNotBookedNotice notices={[shown(missing), shown(failed)]} onDismiss={() => {}} />)

    expect(await axe(container)).toHaveNoViolations()
  })
})

describe('worklogNoticeText', () => {
  it('joins the texts and is empty without notices', () => {
    expect(worklogNoticeText([missing, failed])).toBe(`${MISSING_TEXT} ${FAILED_TEXT}`)
    expect(worklogNoticeText([{ ...failed, reason: 'parked' }])).toBe(FAILED_TEXT)
    expect(worklogNoticeText(undefined)).toBe('')
  })
})

describe('replaceWorklogNotices', () => {
  it('keeps the notices of other entries and replaces those of the saved one', () => {
    const again: WorklogNotBooked = { ...missing, reason: 'failed' }

    expect(replaceWorklogNotices([shown(missing), shown(failed)], 1, [again])).toEqual([shown(failed), shown(again)])
    expect(replaceWorklogNotices([shown(missing), shown(failed)], 1)).toEqual([shown(failed)])
  })

  it('settles the notice of a human entry that a save of its agent session brought', () => {
    const ofSession = replaceWorklogNotices([], 10, [missing])
    expect(ofSession).toEqual([shown(missing, 10)])

    // The session is saved again, the human entry itself is, or another session of it is.
    expect(replaceWorklogNotices(ofSession, 10)).toEqual([])
    expect(replaceWorklogNotices(ofSession, 1)).toEqual([])
    expect(replaceWorklogNotices(ofSession, 11, [missing])).toEqual([shown(missing, 11)])
  })
})

describe('dropWorklogNotices', () => {
  it('drops the notices of deleted entries only', () => {
    expect(dropWorklogNotices([shown(missing), shown(failed)], [1, 9])).toEqual([shown(failed)])
  })
})
