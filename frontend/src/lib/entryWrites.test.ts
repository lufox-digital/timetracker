/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { QueryClient } from '@tanstack/solid-query'
import { describe, expect, it } from 'vitest'

import { noteStoredRow, queueEntryWrite, rebaseContent, storedSince, type EntryContent } from './entryWrites'

const ROW: EntryContent = {
  date: '16/06/2026', start: '09:00', end: '10:30', ticket: 'ABC-1', description: 'Work',
  customer: 1, project: 4, activity: 5, extTicket: '',
}

describe('entryWrites', () => {
  it('runs the writes of an entry one after another, also after one failed', async () => {
    const client = new QueryClient()
    const log: string[] = []
    let finishFirst: () => void = () => undefined
    const first = queueEntryWrite(client, 1, () => new Promise<void>((_resolve, reject) => {
      log.push('first')
      finishFirst = () => reject(new Error('refused'))
    }))
    const second = queueEntryWrite(client, 1, async () => { log.push('second') })
    const other = queueEntryWrite(client, 2, async () => { log.push('other entry') })
    await other
    expect(log).toEqual(['first', 'other entry'])

    finishFirst()
    await expect(first).rejects.toThrow('refused')
    await second
    expect(log).toEqual(['first', 'other entry', 'second'])
  })

  it('follows the rows the own writes stored since a version, per query client', () => {
    const client = new QueryClient()
    noteStoredRow(client, 1, 4, { version: 5, end: '12:00' })
    noteStoredRow(client, 1, 5, { version: 6, end: '12:15' })

    expect(storedSince(client, 1, 4)).toEqual({ version: 6, end: '12:15' })
    expect(storedSince(client, 1, 6)).toBeUndefined()
    expect(storedSince(client, 2, 4)).toBeUndefined()
    expect(storedSince(new QueryClient(), 1, 4)).toBeUndefined()
    expect(storedSince(client, 1, undefined)).toBeUndefined()
  })

  it('sends what a write changed over the row stored since, the rest as stored', () => {
    const edited = { ...ROW, date: '2026-06-16', ticket: 'xyz-9 ', description: 'Work' }
    const stored = { ...ROW, end: '12:00', description: 'Left' }

    expect(rebaseContent(edited, ROW, stored)).toEqual({ ...ROW, date: '2026-06-16', ticket: 'xyz-9 ', end: '12:00', description: 'Left' })
  })
})
