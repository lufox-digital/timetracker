/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { describe, expect, it } from 'vitest'

import { ApiError } from '../api/client'
import { syncOneByOne } from './subticketRun'

/** Projects 1, 2, … on the given ticket systems; `answers` holds the failure of a project. */
async function run(systems: number[], answers: Record<number, Error | undefined>, stopAfter = Infinity) {
  const asked: number[] = []
  let done = 0
  const failed = await syncOneByOne(
    systems.map((ticket_system_id, index) => ({ project_id: index + 1, project: `P${index + 1}`, customer: 'Acme', ticket_system_id })),
    {
      sync: (id) => {
        asked.push(id)

        return answers[id] === undefined ? Promise.resolve() : Promise.reject(answers[id])
      },
      onDone: () => { done += 1 },
      isStopped: () => asked.length >= stopAfter,
    },
  )

  return { asked, done, failed: failed.map(({ project, reason }) => `${project}: ${reason}`) }
}

const late = new ApiError(504, 'No answer.')

describe('syncOneByOne', () => {
  it('syncs each project and goes on after a failure', async () => {
    expect(await run([1, 1, 1], { 2: new ApiError(400, 'No lead.') })).toEqual({ asked: [1, 2, 3], done: 3, failed: ['P2: No lead.'] })
  })

  it('leaves out the other projects of a ticket system after two missed answers in a row', async () => {
    expect(await run([1, 1, 1, 2], { 1: late, 2: late })).toEqual({ asked: [1, 2, 4], done: 4, failed: ['P1: No answer.', 'P2: No answer.', 'P3: No answer.'] })
  })

  it.each([
    ['a success', {}],
    ['an answer with an error', { 2: new ApiError(502, 'Error.') }],
  ])('counts again after %s', async (_name, between) => {
    expect((await run([1, 1, 1, 1], { 1: late, 3: late, ...between })).asked).toEqual([1, 2, 3, 4])
  })

  it('does not count again after a missing setting', async () => {
    expect((await run([1, 1, 1, 1], { 1: late, 2: new ApiError(400, 'No lead.'), 3: late })).asked).toEqual([1, 2, 3])
  })

  it('names the projects that a stop left out', async () => {
    expect(await run([1, 1, 2], {}, 1)).toEqual({
      asked: [1],
      done: 1,
      failed: ['P2: Not synced, because the sync was stopped.', 'P3: Not synced, because the sync was stopped.'],
    })
  })

  it('sends nothing more when the network or the session is gone', async () => {
    const result = await run([1, 2, 3], { 1: new TypeError('Failed to fetch') })

    expect(result.asked).toEqual([1])
    expect(result.failed).toHaveLength(3)
  })
})
