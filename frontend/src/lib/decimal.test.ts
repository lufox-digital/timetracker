/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { describe, expect, it } from 'vitest'

import { parseDecimal, parseNumberField } from './decimal'

describe('parseDecimal', () => {
  it.each([
    ['7', 7],
    ['7.5', 7.5],
    ['7,5', 7.5],
    ['7,2', 7.2],
    [' 7,25 ', 7.25],
    ['0', 0],
    [',5', 0.5],
    ['.5', 0.5],
    ['7,', 7],
    ['-1,5', -1.5],
  ])('reads %j as %d', (raw, expected) => {
    expect(parseDecimal(raw)).toBe(expected)
  })

  it.each(['', '  ', '7h', '7,5,1', '1.000,5', 'abc', '7 5', ',', '1e3'])('rejects %j', (raw) => {
    expect(parseDecimal(raw)).toBeNull()
  })
})

describe('parseNumberField', () => {
  // An emptied number field means 0; anything else reads as parseDecimal does.
  it.each([
    ['', 0],
    ['  ', 0],
    ['7,5', 7.5],
    ['7h', null],
  ])('reads %j as %s', (raw, expected) => {
    expect(parseNumberField(raw)).toBe(expected)
  })
})
