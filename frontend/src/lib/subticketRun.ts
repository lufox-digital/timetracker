/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { ApiError, apiErrorMessage } from '../api/client'
import { m } from '../paraglide/messages.js'

/** A project that one web request had no time for (POST /projects/syncsubtickets). */
export interface UntriedProject {
  project_id: number
  project: string
  customer: string
  ticket_system_id: number
}

export interface FailedProject {
  project: string
  customer: string
  reason: string
}

// So many answers missed in a row leave out the other projects of a ticket system,
// as the server does within one run: each could wait for a whole time limit.
const MISSED_ANSWERS_TO_SKIP = 2

interface RunState {
  /** Answers that a ticket system missed in a row. */
  missed: Map<number, number>
  /** Why no more requests are sent, for one ticket system or (key null) for all. */
  leftOut: Map<number | null, string>
}

/** Counts a failed request, and says in `leftOut` when it is pointless to send more. */
function noteFailure(caught: unknown, message: string, systemId: number, { missed, leftOut }: RunState): void {
  if (!(caught instanceof ApiError)) {
    // The session or the network is gone, so every other request would fail as well.
    leftOut.set(null, message)
  } else if (caught.status === 504) {
    missed.set(systemId, (missed.get(systemId) ?? 0) + 1)
    if (missed.get(systemId) === MISSED_ANSWERS_TO_SKIP) {
      leftOut.set(systemId, message)
    }
  } else if (caught.status !== 400) {
    missed.delete(systemId) // A 400 names a setting and says nothing about the answers of Jira.
  }
}

/**
 * Syncs the projects one after the other, each in a request of its own, and returns the
 * ones that failed or were left out. A stop lets the running request finish.
 */
export async function syncOneByOne(
  projects: readonly UntriedProject[],
  run: { sync: (projectId: number) => Promise<unknown>; onDone: () => void; isStopped: () => boolean },
): Promise<FailedProject[]> {
  const failed: FailedProject[] = []
  const state: RunState = { missed: new Map(), leftOut: new Map() }
  const { missed, leftOut } = state

  for (const project of projects) {
    const systemId = project.ticket_system_id
    if (run.isStopped() && !leftOut.has(null)) {
      leftOut.set(null, m.admin_sync_stopped())
    }
    const reason = leftOut.get(null) ?? leftOut.get(systemId)
    if (reason !== undefined) {
      failed.push({ ...project, reason })
      if (!leftOut.has(null)) {
        run.onDone()
      }
      continue
    }

    try {
      await run.sync(project.project_id)
      missed.delete(systemId)
    } catch (caught) {
      const message = apiErrorMessage(caught, m.app_load_error())
      failed.push({ ...project, reason: message })
      noteFailure(caught, message, systemId, state)
    }
    run.onDone()
  }

  return failed
}
