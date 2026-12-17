/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { render } from '@solidjs/testing-library'
import { describe, expect, it } from 'vitest'
import { axe } from 'vitest-axe'

import type { SyncRun } from '../api/worklogSync'
import { DEFAULT_PREF, setDateFormat } from '../lib/dateFormat'
import { reasonText, SyncRunSummary } from './SyncRunSummary'

function makeRun(overrides: Partial<SyncRun> = {}): SyncRun {
  return {
    id: 1,
    type: 'import',
    status: 'completed',
    ticket_system_id: 1,
    triggered_by: 'jdoe',
    scope: {},
    counters: {},
    started_at: '2026-07-10T08:00:00+00:00',
    finished_at: '2026-07-10T08:01:00+00:00',
    ...overrides,
  }
}

describe('SyncRunSummary', () => {
  it('renders the status badge, counters and one item for a completed run', async () => {
    const run = makeRun({
      status: 'completed',
      counters: { created: 3, orphaned: 1 },
      items: [
        {
          kind: 'conflict',
          issue_key: 'ABC-1',
          remote_worklog_id: null,
          entry_id: 7,
          day: '2026-07-01',
          author: 'jdoe',
          reason: 'both changed',
          payload: null,
          created_at: '2026-07-10T08:00:30+00:00',
        },
      ],
    })
    const { container, getByText, unmount } = render(() => <SyncRunSummary run={run} />)

    // Status badge: semantic class + localized text (never colour-only).
    const badge = container.querySelector('.sync-status')
    expect(badge?.className).toContain('is-completed')
    expect(badge?.textContent).toBe('Completed')

    // Counters table: a known key is humanized, an unknown key falls back to its raw key.
    expect(getByText('Created')).toBeTruthy()
    expect(getByText('3')).toBeTruthy()
    expect(getByText('orphaned')).toBeTruthy()
    expect(getByText('1')).toBeTruthy()

    // Item line: kind badge + issue key + reason.
    expect(getByText('ABC-1')).toBeTruthy()
    expect(getByText('both changed')).toBeTruthy()

    expect(await axe(container)).toHaveNoViolations()
    unmount()
  })

  it('renders the failed badge with its class and label', async () => {
    const run = makeRun({ status: 'failed', counters: { errors: 2 } })
    const { container, unmount } = render(() => <SyncRunSummary run={run} />)

    const badge = container.querySelector('.sync-status')
    expect(badge?.className).toContain('is-failed')
    expect(badge?.textContent).toBe('Failed')

    expect(await axe(container)).toHaveNoViolations()
    unmount()
  })

  it('names what was done, each failed item and the next step for a run completed with errors (#1095)', async () => {
    const run = makeRun({
      type: 'sync',
      status: 'completed_with_errors',
      counters: { pushed: 4, errors: 1 },
      items: [
        {
          kind: 'error',
          issue_key: 'TIM-3',
          remote_worklog_id: null,
          entry_id: null,
          day: '2026-07-03',
          author: null,
          reason: 'Issue does not exist or you do not have permission to see it.',
          payload: null,
          created_at: '2026-07-10T08:00:30+00:00',
        },
      ],
    })
    const { container, getByRole, getByText, unmount } = render(() => <SyncRunSummary run={run} />)

    const badge = container.querySelector('.sync-status')
    expect(badge?.className).toContain('is-completed_with_errors')
    expect(badge?.textContent).toBe('Completed with errors')

    // What was done, in words.
    expect(getByText('Transferred to Jira')).toBeTruthy()
    expect(getByText('Failed')).toBeTruthy()

    // Which items failed: date, ticket and the reason the remote system gave.
    const failed = getByRole('table', { name: 'Failed items' })
    const cells = [...failed.querySelectorAll('tbody td')].map((cell) => cell.textContent)
    expect(cells).toEqual(['2026-07-03', 'TIM-3', 'Issue does not exist or you do not have permission to see it.'])

    // What the user can do.
    expect(container.querySelector('.sync-next-step')?.textContent).toBe(
      'What now: fix the cause given in the Reason column, then start the run again. What this run already transferred or imported is not created twice.',
    )

    expect(await axe(container)).toHaveNoViolations()
    unmount()
  })

  it('words the next step as an import for an import run and as an execute for a preview (#1095)', () => {
    const item = {
      kind: 'error',
      issue_key: 'TIM-3',
      remote_worklog_id: 502,
      entry_id: null,
      day: '2026-07-03',
      author: null,
      reason: 'worklog crosses midnight; import manually',
      payload: { day: '2026-07-03' },
      created_at: '2026-07-10T08:00:30+00:00',
    }
    const imported = render(() => (
      <SyncRunSummary run={makeRun({ status: 'completed_with_errors', counters: { created: 1, errors: 1 }, items: [item] })} />
    ))
    expect(imported.container.querySelector('.sync-next-step')?.textContent).toBe(
      'What now: fix the cause given in the Reason column, then import again. What this import already created is not created twice.',
    )
    imported.unmount()

    const preview = render(() => (
      <SyncRunSummary
        run={makeRun({ status: 'completed_with_errors', scope: { dry_run: true }, counters: { would_create: 1, errors: 1 }, items: [item] })}
      />
    ))
    expect(preview.container.querySelector('.sync-next-step')?.textContent).toBe(
      'You can import the rest now. Then fix the cause given in the Reason column and import again to fetch these too; nothing is created twice.',
    )
    preview.unmount()
  })

  it('states a run-level failure once, as a sentence, not as a row of the failed items (#1095)', async () => {
    const run = makeRun({
      status: 'failed',
      counters: {},
      items: [{
          kind: 'error',
          issue_key: null,
          remote_worklog_id: null,
          entry_id: null,
          day: null,
          author: null,
          reason: 'Jira: some database went away',
          payload: null,
          created_at: '2026-07-10T08:00:30+00:00',
        }],
    })
    const { container, queryByRole, unmount } = render(() => <SyncRunSummary run={run} />)

    expect(queryByRole('table', { name: 'Failed items' })).toBeNull()
    expect(container.querySelector('.sync-run-error')?.textContent).toBe('The run stopped: Jira: some database went away')
    expect(container.querySelector('.sync-next-step')?.textContent).toBe('What now: fix the cause named here, then start the run again.')
    // No stray dash for the empty counters of a run that has something to say.
    expect(container.querySelector('.sync-counters-empty')).toBeNull()
    expect(queryByRole('link')).toBeNull()

    expect(await axe(container)).toHaveNoViolations()
    unmount()
  })

  it('offers a link to connect Jira when a run stopped on a missing authorization (#1095)', async () => {
    const run = makeRun({
      status: 'failed',
      ticket_system_id: 7,
      // The run used the viewer's own token (the test config's userName).
      triggered_by: 'unittest',
      counters: {},
      items: [{
          kind: 'error',
          issue_key: null,
          remote_worklog_id: null,
          entry_id: null,
          day: null,
          author: null,
          reason: 'Jira: 401 - Unauthorized.',
          payload: { jira_authorization_required: true },
          created_at: '2026-07-10T08:00:30+00:00',
        }],
    })
    const { container, getByRole, unmount } = render(() => <SyncRunSummary run={run} />)

    expect(container.querySelector('.sync-run-error')?.textContent).toBe(
      'The run stopped: Jira refused access because unittest has no valid Jira connection.',
    )
    expect(container.querySelector('.sync-next-step')?.textContent).toContain('What now: connect to Jira, then start the run again.')
    // TimeTracker's connect page of the run's ticket system, for Jira Server and Cloud alike.
    const link = getByRole('link', { name: 'Connect Jira' })
    expect(link).toHaveAttribute('href', '/jira/connect/7')

    expect(await axe(container)).toHaveNoViolations()
    unmount()
  })

  it('names whose Jira connection is missing and offers no link to anyone else (#1095)', () => {
    const run = makeRun({
      status: 'failed',
      triggered_by: 'developer',
      items: [{
          kind: 'error',
          issue_key: null,
          remote_worklog_id: null,
          entry_id: null,
          day: null,
          author: null,
          reason: 'Jira: 401 - Unauthorized.',
          payload: { jira_authorization_required: true },
          created_at: '2026-07-10T08:00:30+00:00',
        },
      ],
    })
    const { container, queryByRole, unmount } = render(() => <SyncRunSummary run={run} />)

    expect(container.querySelector('.sync-run-error')?.textContent).toBe(
      'The run stopped: Jira refused access because developer has no valid Jira connection.',
    )
    expect(container.querySelector('.sync-next-step')?.textContent).toBe('What now: developer has to connect to Jira; then start the run again.')
    expect(queryByRole('link')).toBeNull()
    unmount()
  })

  it('takes only the last error of a stopped run as its cause; earlier ones stay item rows (#1095)', () => {
    const error = (reason: string) => ({
      kind: 'error',
      issue_key: null,
      remote_worklog_id: null,
      entry_id: null,
      day: null,
      author: null,
      reason,
      payload: null,
      created_at: '2026-07-10T08:00:30+00:00',
    })
    const run = makeRun({ status: 'failed', items: [error('Jira: search notice'), error('Jira: some database went away')] })
    const { container, getByRole, unmount } = render(() => <SyncRunSummary run={run} />)

    expect(container.querySelector('.sync-run-error')?.textContent).toBe('The run stopped: Jira: some database went away')
    const reasons = [...getByRole('table', { name: 'Failed items' }).querySelectorAll('tbody tr td:last-child')].map((cell) => cell.textContent)
    expect(reasons).toEqual(['Jira: search notice'])
    unmount()
  })

  it('never links to an authorize URL stored in the payload, such as Atlassian\u2019s for Jira Cloud', () => {
    const run = makeRun({
      status: 'failed',
      triggered_by: 'unittest',
      items: [{
          kind: 'error',
          issue_key: null,
          remote_worklog_id: null,
          entry_id: null,
          day: null,
          author: null,
          reason: 'Jira: 401 - Unauthorized.',
          payload: { authorize_url: 'https://auth.atlassian.com/authorize?client_id=abc&state=c2lnbmVkLXN0YXRl&response_type=code' },
          created_at: '2026-07-10T08:00:30+00:00',
        }],
    })
    const { queryByRole, unmount } = render(() => <SyncRunSummary run={run} />)

    expect(queryByRole('link')).toBeNull()
    unmount()
  })

  it('names the remap of entries waiting for the internal Jira and why one failed (#1118)', () => {
    const run = makeRun({
      status: 'completed_with_errors',
      counters: { remapped: 2, would_remap: 3, errors: 1 },
      items: [
        {
          kind: 'error',
          issue_key: 'EXT-1',
          remote_worklog_id: null,
          entry_id: 7,
          day: null,
          author: null,
          reason: 'internal ticket remap failed: Jira: You do not have permission',
          payload: null,
          created_at: '2026-07-10T08:00:30+00:00',
        },
      ],
    })
    const { getByText, unmount } = render(() => <SyncRunSummary run={run} />)

    expect(getByText('Remapped to the internal Jira')).toBeTruthy()
    expect(getByText('Would remap to the internal Jira')).toBeTruthy()
    expect(getByText('Could not book the entry in the internal Jira: Jira: You do not have permission')).toBeTruthy()
    unmount()
  })

  it('shows the app\u2019s own reasons translated and keeps the remote text (#1095)', () => {
    const item = (reason: string) => ({
      kind: 'error',
      issue_key: 'TIM-3',
      remote_worklog_id: null,
      entry_id: null,
      day: null,
      author: null,
      reason,
      payload: null,
      created_at: '2026-07-10T08:00:30+00:00',
    })
    const run = makeRun({
      status: 'completed_with_errors',
      counters: { errors: 3 },
      items: [
        item('worklog fetch failed: Issue does not exist or you do not have permission to see it.'),
        item('worklog crosses midnight; import manually'),
        item('Jira: Unknown Guzzle exception: 400 Bad Request'),
        item('pull failed: worklog crosses midnight'),
        { ...item('remote worklog absent; local entry removed'), kind: 'local_only' },
      ],
    })
    const { container, getByRole, unmount } = render(() => <SyncRunSummary run={run} />)

    const reasons = [...getByRole('table', { name: 'Failed items' }).querySelectorAll('tbody tr td:last-child')].map((cell) => cell.textContent)
    expect(reasons).toEqual([
      "Could not read the ticket's worklogs: Issue does not exist or you do not have permission to see it.",
      'The worklog crosses midnight; please enter it by hand.',
      'Jira: Unknown Guzzle exception: 400 Bad Request',
      'Could not take over the change from Jira: The worklog crosses midnight; please enter it by hand.',
    ])
    // Items that are not errors (here: local only) are listed below with the same translation.
    expect(container.querySelector('.sync-item-reason')?.textContent).toBe('The worklog is gone from Jira; the entry was removed here.')
    unmount()
  })

  // Every fixed reason the backend stores on an item, outside the ones above: the
  // verify and sync reports and the reconciliation decisions they record (#1095).
  it.each([
    ['Jira worklog has no matching entry (import candidate)', 'The Jira worklog has no matching entry here; it can be imported.'],
    [
      'Jira worklog has no matching entry; this run could not tell an import candidate from the move of an entry it failed to verify',
      'The Jira worklog has no matching entry here; this run could not tell whether it is new or belongs to an entry it failed to check.',
    ],
    [
      'Jira worklog has no matching entry; no default import activity configured',
      'The Jira worklog has no matching entry here and was not imported: no default activity for imports is set.',
    ],
    ['local changed since base', 'Changed here since the last sync.'],
    ['remote changed since base', 'Changed in Jira since the last sync.'],
    ['both dirty on disjoint fields', 'Changed here and in Jira since the last sync, in different fields.'],
    ['both sides changed the same field(s)', 'Changed here and in Jira since the last sync, in the same field.'],
    ['differs but no base to attribute the change', 'Differs from Jira, and no earlier sync shows which side changed.'],
    ['linked remote worklog not found', 'The linked Jira worklog was not found.'],
    [
      'change refused by Personio; not modified: 2026-07-01',
      'Personio refused the change: the attendance is approved, the API credential lacks the permission, or the day’s update limit is reached. Not changed: 2026-07-01',
    ],
    [
      'Personio already holds attendance; day not exported: 2026-07-01',
      'Personio already holds attendance that TimeTracker has no record of. Day not exported: 2026-07-01',
    ],
    [
      'period no longer exists in Personio; exported again by the next run: 2026-07-01',
      'An exported period no longer exists in Personio. The next run that covers the day exports it again: 2026-07-01',
    ],
    [
      'entry linked to another worklog during the push; compared again on the next run',
      'The entry was linked to another worklog during the transfer; the next sync compares it with Jira again.',
    ],
    [
      'pull failed: the entry was changed or held by another write in TimeTracker since it was read; it keeps its stored state, and the next run compares it with Jira again',
      'Could not take over the change from Jira: The entry was changed or held by another write in TimeTracker since it was read; it keeps its saved state, and the next sync compares it with Jira again.',
    ],
    [
      'internal ticket remap failed: the entry was changed or held by another write in TimeTracker since it was read; it keeps its stored state, and the next run compares it with Jira again',
      'Could not book the entry in the internal Jira: The entry was changed or held by another write in TimeTracker since it was read; it keeps its saved state, and the next sync compares it with Jira again.',
    ],
    [
      'worklog left in Jira, remove it there: TIM-1, worklog 9001',
      'A worklog booked for an entry linked to another worklog meanwhile was left in Jira; remove it there: TIM-1, worklog 9001',
    ],
    [
      'relink failed: the entry was changed or held by another write in TimeTracker since it was read; it keeps its stored state, and the next run compares it with Jira again',
      'Could not link the entry to its new worklog in Jira: The entry was changed or held by another write in TimeTracker since it was read; it keeps its saved state, and the next sync compares it with Jira again.',
    ],
  ])('translates the stored reason %j', (stored, shown) => {
    expect(reasonText(stored)).toBe(shown)
  })

  // A reason carries remote text, such as a Personio absence type name: a name that is
  // also an Object.prototype property must stay text, not be looked up as a reason.
  it.each(['__proto__', 'constructor', 'toString', 'hasOwnProperty'])('keeps the remote text %j as it came', (name) => {
    expect(reasonText(name)).toBe(name)
    expect(reasonText(`no TT activity for Personio absence type: ${name}`)).toBe(`No activity for the Personio absence type: ${name}`)
  })

  it('shows the day of a failed item in the user\u2019s date format, a dash without one', () => {
    setDateFormat({ mode: 'custom', pattern: 'DD.MM.YYYY' })
    try {
      const failed = (day: string | null) => ({
        kind: 'error',
        issue_key: 'TIM-3',
        remote_worklog_id: null,
        entry_id: null,
        day,
        author: null,
        reason: 'refused',
        payload: null,
        created_at: '2026-07-10T08:00:30+00:00',
      })
      const run = makeRun({ status: 'completed_with_errors', counters: { errors: 2 }, items: [failed('2026-07-03'), failed(null)] })
      const { getByRole, unmount } = render(() => <SyncRunSummary run={run} />)

      const days = [...getByRole('table', { name: 'Failed items' }).querySelectorAll('tbody tr td:first-child')].map((cell) => cell.textContent)
      expect(days).toEqual(['03.07.2026', '—'])
      unmount()
    } finally {
      setDateFormat(DEFAULT_PREF)
    }
  })

  it('leaves the status to the caller when it shows its own headline', () => {
    const { container, unmount } = render(() => <SyncRunSummary run={makeRun({ counters: { created: 1 } })} showStatus={false} />)

    expect(container.querySelector('.sync-status')).toBeNull()
    unmount()
  })

  it('shows no failed items and no next step for a run that completed', () => {
    const { container, unmount } = render(() => <SyncRunSummary run={makeRun({ counters: { created: 2 } })} />)

    expect(container.querySelector('.sync-failed')).toBeNull()
    expect(container.querySelector('.sync-next-step')).toBeNull()
    unmount()
  })

  it('shows a muted dash and no table when there are no counters', async () => {
    const run = makeRun({ counters: {} })
    const { container, unmount } = render(() => <SyncRunSummary run={run} />)

    expect(container.querySelector('.sync-counters')).toBeNull()
    expect(container.querySelector('.sync-counters-empty')?.textContent).toBe('—')

    expect(await axe(container)).toHaveNoViolations()
    unmount()
  })
})
