/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import type { QueryClient } from '@tanstack/solid-query'

import { dmyToIso, parseTime } from './timeParse'

// The writes of an entry run one after another (#1118). Each one names the
// version of the row it was made from, and the server refuses it once that
// version is gone: two writes of the app's own in flight at once (an auto-save
// and a Prolong, or the save sent on leaving the page and one made after coming
// back) would refuse each other. Here each waits for the one before it and
// learns which rows the app's own writes stored since.
//
// Kept per query client, like the rows themselves: it outlives the grid, whose
// save on leaving can still run when the grid is shown again.

/** The content of an entry as a write sends it. */
export interface EntryContent {
  date: string
  start: string
  end: string
  ticket: unknown
  description: unknown
  customer: unknown
  project: unknown
  activity: unknown
  extTicket: unknown
}

interface WriteLog<Row> {
  tail: Promise<void>
  // The row a write of this app stored, by the version that write named.
  stored: Map<number, Row>
}

type Logs = Map<number, WriteLog<unknown>>

const logsByClient = new WeakMap<QueryClient, Logs>()

function logOf<Row>(client: QueryClient, id: number): WriteLog<Row> {
  let logs = logsByClient.get(client)
  if (logs === undefined) {
    logs = new Map()
    logsByClient.set(client, logs)
  }
  let log = logs.get(id)
  if (log === undefined) {
    log = { tail: Promise.resolve(), stored: new Map() }
    logs.set(id, log)
  }

  return log as WriteLog<Row>
}

/** Runs write once every earlier write of the entry is done, whatever their
 *  outcome; resolves or rejects as write does. */
export function queueEntryWrite<T>(client: QueryClient, id: number, write: () => Promise<T>): Promise<T> {
  const log = logOf(client, id)
  const run = log.tail.then(write)
  log.tail = run.then(() => undefined, () => undefined)

  return run
}

/** Notes that a write naming `version` stored `row`. */
export function noteStoredRow<Row extends { version?: number }>(client: QueryClient, id: number, version: number | undefined, row: Row): void {
  if (version !== undefined && row.version !== undefined && row.version !== version) {
    logOf<Row>(client, id).stored.set(version, row)
  }
}

/** The row the app's own writes stored since `version`, if any: a write made
 *  from that version goes out onto this row instead. */
export function storedSince<Row extends { version?: number }>(client: QueryClient, id: number, version: number | undefined): Row | undefined {
  const stored = logOf<Row>(client, id).stored
  let row: Row | undefined
  let next = version === undefined ? undefined : stored.get(version)
  while (next !== undefined) {
    row = next
    next = next.version === undefined ? undefined : stored.get(next.version)
  }

  return row
}

// How each field compares: the row lists the date as d/m/Y and a time as H:i,
// a write sends an ISO date, an upper-cased ticket and numeric ids.
const SAME_AS: Record<keyof EntryContent, (value: unknown) => string> = {
  date: (value) => isoDay(value),
  start: (value) => clockTime(value),
  end: (value) => clockTime(value),
  ticket: (value) => String(value ?? '').toUpperCase().trim(),
  description: (value) => String(value ?? ''),
  customer: (value) => String(Number(value ?? 0)),
  project: (value) => String(Number(value ?? 0)),
  activity: (value) => String(Number(value ?? 0)),
  extTicket: (value) => String(value ?? ''),
}

function clockTime(value: unknown): string {
  const text = String(value ?? '')

  return parseTime(text) ?? text
}

function isoDay(value: unknown): string {
  const text = String(value ?? '')

  return text.includes('-') ? text : (dmyToIso(text) ?? text)
}

/** Whether `stored` holds the content `sent`: what the server keeps of a save that
 *  committed. On a project mirrored to an internal Jira the server stores the
 *  internal ticket and keeps the typed one as the original key. */
export function holdsContent(stored: EntryContent, sent: EntryContent): boolean {
  const ticket = SAME_AS.ticket(sent.ticket)
  const remapped = ticket !== '' && ticket === SAME_AS.ticket(stored.extTicket)

  return (Object.keys(SAME_AS) as (keyof EntryContent)[]).every((key) => {
    if (remapped && (key === 'ticket' || key === 'extTicket')) {
      return true
    }

    return SAME_AS[key](stored[key]) === SAME_AS[key](sent[key])
  })
}

/** The content a write made from `from` sends once the app's own writes stored
 *  `onto`: what it changed against `from`, over `onto` for everything else.
 *  The edits of both reach the server, and neither undoes the other. The ticket
 *  and its original (a mirrored project's typed key) go together: a changed ticket
 *  keeps the original the write sent, or the server would mirror the old one. */
export function rebaseContent(content: EntryContent, from: EntryContent, onto: EntryContent): EntryContent {
  const rebased: Record<keyof EntryContent, unknown> = { ...content }
  const ticketChanged = SAME_AS.ticket(content.ticket) !== SAME_AS.ticket(from.ticket)
  for (const key of Object.keys(SAME_AS) as (keyof EntryContent)[]) {
    if (SAME_AS[key](content[key]) === SAME_AS[key](from[key]) && !(ticketChanged && key === 'extTicket')) {
      rebased[key] = onto[key]
    }
  }

  return { ...rebased, date: isoDay(rebased.date), start: String(rebased.start ?? ''), end: String(rebased.end ?? '') }
}
