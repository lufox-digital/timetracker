/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { describe, expect, it } from 'vitest'
import { deriveProjectForTicket, type DerivableProject, linkCustomerAndProject } from './projectDerivation'

const project = (id: number, active: boolean, jiraId: string, extra: Partial<DerivableProject> = {}): DerivableProject => ({
  id,
  active,
  jiraId,
  subtickets: '',
  lastBookedByUser: '',
  ...extra,
})

// The rows behind #687, copied from production: seven projects share the DHLSUP
// prefix and only 849/982 are still active. Ordered by id, as /getAllProjects
// returns them.
const dhl = (): DerivableProject[] => [
  project(49, false, 'DHLSUP'), // DHL IntraShip Support — the one the report shows
  project(457, false, 'DHLSUP'),
  project(848, false, 'DHLSUP'),
  project(849, true, 'DHLSUP'), // DHL Shipping M1 Support
  project(850, false, 'DHLSUP'),
  project(870, false, 'DHLSUP'),
  project(982, true, 'DHLSUP'), // DHL (New) Shipping M2 Support
]

describe('deriveProjectForTicket', () => {
  it('never derives an inactive project, and picks the live successor (#687)', () => {
    const derived = deriveProjectForTicket('DHLSUP-123', dhl())

    expect(derived?.id).toBe(982)
    expect(derived?.active).toBe(true)
  })

  it('fills nothing when every project matching the prefix is retired', () => {
    const retired = dhl().map((candidate) => ({ ...candidate, active: false }))

    expect(deriveProjectForTicket('DHLSUP-123', retired)).toBeUndefined()
  })

  it('breaks a tie on the id, not on the order the rows arrive in', () => {
    const reversed = [...dhl()].reverse()

    expect(deriveProjectForTicket('DHLSUP-123', reversed)?.id).toBe(982)
  })

  it('prefers the project this user booked on last when several are active', () => {
    const projects = dhl().map((candidate) => (candidate.id === 982 ? { ...candidate, lastBookedByUser: '2026-09-09' } : candidate))

    expect(deriveProjectForTicket('DHLSUP-123', projects)?.id).toBe(982)
  })

  it('takes the youngest active match when the user has no history on any of them', () => {
    // 849 and 982 are both active; 982 is the successor the report calls correct.
    expect(deriveProjectForTicket('DHLSUP-123', dhl())?.id).toBe(982)
  })

  it('ignores a booking history on an inactive project', () => {
    const projects = dhl().map((candidate) => (candidate.id === 49 ? { ...candidate, lastBookedByUser: '2026-09-16' } : candidate))

    expect(deriveProjectForTicket('DHLSUP-123', projects)?.id).toBe(982)
  })

  it('lets a booking history beat the younger project', () => {
    const projects = dhl().map((candidate) => (candidate.id === 849 ? { ...candidate, lastBookedByUser: '2026-08-01' } : candidate))

    expect(deriveProjectForTicket('DHLSUP-123', projects)?.id).toBe(849)
  })

  it('lets an exact subticket hit win over a prefix match', () => {
    const projects = [...dhl(), project(1000, true, 'OTHER', { subtickets: 'DHLSUP-123, DHLSUP-124' })]

    expect(deriveProjectForTicket('DHLSUP-123', projects)?.id).toBe(1000)
  })

  it('does not let an INACTIVE subticket hit shadow an active prefix match', () => {
    const projects = [...dhl(), project(1000, false, 'OTHER', { subtickets: 'DHLSUP-123' })]

    expect(deriveProjectForTicket('DHLSUP-123', projects)?.id).toBe(982)
  })

  it('matches a prefix listed among several (#453)', () => {
    const projects = [project(896, true, 'OPSDHL, DHLX')]

    expect(deriveProjectForTicket('DHLX-7', projects)?.id).toBe(896)
  })

  it('accepts a colon separator and normalises case', () => {
    expect(deriveProjectForTicket('dhlsup:9', dhl())?.id).toBe(982)
  })

  it('returns undefined for an empty ticket or no match', () => {
    expect(deriveProjectForTicket('   ', dhl())).toBeUndefined()
    expect(deriveProjectForTicket('NOPE-1', dhl())).toBeUndefined()
  })
})

// #1084: the customer and project of an entry (or a preset) belong together.
describe('linkCustomerAndProject', () => {
  const owned = [{ id: 9, customer: 7 }, { id: 10, customer: 8 }, { id: 11, customer: 0 }, { id: 12 }, { id: 13, customer: 8, global: true }]

  it('picking a project sets its customer when none is chosen', () => {
    expect(linkCustomerAndProject('project', { customer: 0, project: 9 }, owned)).toEqual({ customer: 7 })
  })

  it('picking a project replaces a customer it does not belong to', () => {
    expect(linkCustomerAndProject('project', { customer: 8, project: 9 }, owned)).toEqual({ customer: 7 })
  })

  it('picking a project of the chosen customer changes nothing', () => {
    expect(linkCustomerAndProject('project', { customer: 7, project: 9 }, owned)).toEqual({})
  })

  it('a project whose customer is unknown leaves the customer alone', () => {
    expect(linkCustomerAndProject('project', { customer: 0, project: 99 }, owned)).toEqual({})
    expect(linkCustomerAndProject('project', { customer: 8, project: 11 }, owned)).toEqual({})
    expect(linkCustomerAndProject('project', { customer: 8, project: 12 }, owned)).toEqual({})
  })

  it('changing the customer clears a project of another customer', () => {
    expect(linkCustomerAndProject('customer', { customer: 8, project: 9 }, owned)).toEqual({ project: 0 })
  })

  it('changing the customer keeps a project that belongs to it', () => {
    expect(linkCustomerAndProject('customer', { customer: 7, project: 9 }, owned)).toEqual({})
  })

  it('changing the customer keeps a project whose customer is unknown', () => {
    expect(linkCustomerAndProject('customer', { customer: 8, project: 12 }, owned)).toEqual({})
    expect(linkCustomerAndProject('customer', { customer: 8, project: 0 }, owned)).toEqual({})
  })

  // A global project is offered under every customer, so it keeps the customer
  // already chosen, as v4 did; only an empty customer takes the project's own.
  it('picking a global project keeps the chosen customer', () => {
    expect(linkCustomerAndProject('project', { customer: 7, project: 13 }, owned)).toEqual({})
  })

  it('picking a global project sets its customer when none is chosen', () => {
    expect(linkCustomerAndProject('project', { customer: 0, project: 13 }, owned)).toEqual({ customer: 8 })
  })

  it('changing the customer keeps a global project', () => {
    expect(linkCustomerAndProject('customer', { customer: 7, project: 13 }, owned)).toEqual({})
  })

  // Re-deriving the customer from the project would undo the person's clear.
  it('clearing the customer keeps a global project', () => {
    expect(linkCustomerAndProject('customer', { customer: 0, project: 13 }, owned)).toEqual({})
  })

  it('any other field changes nothing', () => {
    expect(linkCustomerAndProject('activity', { customer: 0, project: 9 }, owned)).toEqual({})
  })
})
