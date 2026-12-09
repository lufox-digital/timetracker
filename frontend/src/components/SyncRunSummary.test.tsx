/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { render } from '@solidjs/testing-library'
import { describe, expect, it } from 'vitest'
import { axe } from 'vitest-axe'

import type { SyncRun } from '../api/worklogSync'
import { SyncRunSummary } from './SyncRunSummary'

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

  it('names the cause of a failed run and tells the user to start it again (#1095)', () => {
    const run = makeRun({
      status: 'failed',
      counters: {},
      items: [
        {
          kind: 'error',
          issue_key: null,
          remote_worklog_id: null,
          entry_id: null,
          day: null,
          author: null,
          reason: 'No Jira token for user developer',
          payload: null,
          created_at: '2026-07-10T08:00:30+00:00',
        },
      ],
    })
    const { container, getByRole, unmount } = render(() => <SyncRunSummary run={run} />)

    const cells = [...getByRole('table', { name: 'Failed items' }).querySelectorAll('tbody td')].map((cell) => cell.textContent)
    expect(cells).toEqual(['—', '—', 'No Jira token for user developer'])
    expect(container.querySelector('.sync-next-step')?.textContent).toBe(
      'The run stopped. Fix the cause given in the Reason column, then start the run again.',
    )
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
