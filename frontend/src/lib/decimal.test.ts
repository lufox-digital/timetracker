/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { describe, expect, it } from 'vitest'

import { describeNumber, formatHoursDisplay, formatNumberDisplay, formatNumberInput, parseDecimal, parseDuration, parseNumberField } from './decimal'

describe('parseDecimal under the locale de-DE (decimal comma, group point)', () => {
  it.each([
    ['7', 7],
    ['0', 0],
    ['7,5', 7.5],
    ['7,2', 7.2],
    [' 7,25 ', 7.25],
    [',5', 0.5],
    ['.5', 0.5],
    ['7,', 7],
    ['-1,5', -1.5],
    // The locale's group separator in valid positions follows the locale.
    ['1.000', 1000],
    ['1.000,5', 1000.5],
    ['12.345,67', 12345.67],
    ['1.000.000', 1000000],
    ['-1.000', -1000],
    // Habit input: not valid under the locale, but a plain decimal with a point.
    ['7.5', 7.5],
    ['7.2', 7.2],
    ['1.00', 1],
    ['1.0000', 1],
    // A first group starting with 0 is no grouping, so this is the habit decimal.
    ['0.500', 0.5],
  ])('reads %j as %d', (raw, expected) => {
    expect(parseDecimal(raw, 'de-DE')).toBe(expected)
  })

  it.each(['', '  ', '7h', '7,5,1', '1,000.5', '1.000,5,1', '1.00.000', 'abc', '7 5', ',', '1e3'])('rejects %j', (raw) => {
    expect(parseDecimal(raw, 'de-DE')).toBeNull()
  })
})

describe('parseDecimal under the locale en-US (decimal point, group comma)', () => {
  it.each([
    ['7.5', 7.5],
    ['1,000', 1000],
    ['1,000.5', 1000.5],
    ['1,234,567.25', 1234567.25],
    // Habit input: a decimal comma that is no valid grouping reads as a decimal.
    ['7,5', 7.5],
    ['1,5', 1.5],
    ['0,750', 0.75],
  ])('reads %j as %d', (raw, expected) => {
    expect(parseDecimal(raw, 'en-US')).toBe(expected)
  })

  it.each(['1.000,5', '1,000,5', '1,00,000', '7h'])('rejects %j', (raw) => {
    expect(parseDecimal(raw, 'en-US')).toBeNull()
  })
})

describe('parseDecimal under the locale de-CH (decimal point, group apostrophe)', () => {
  it.each([
    ["1'000", 1000],
    ['1\u2019000', 1000],
    ["1'000.5", 1000.5],
    ["12'345'678", 12345678],
    ['7.5', 7.5],
    ['7,5', 7.5],
    ['1,000', 1],
  ])('reads %j as %d', (raw, expected) => {
    expect(parseDecimal(raw, 'de-CH')).toBe(expected)
  })

  it.each(["1'00", "1'000'0", "'000"])('rejects %j', (raw) => {
    expect(parseDecimal(raw, 'de-CH')).toBeNull()
  })
})

describe('parseDecimal under the locale fr-FR (decimal comma, narrow space group)', () => {
  it.each([
    ['1 000', 1000],
    ['1\u202f000,5', 1000.5],
    ['1\u00a0000', 1000],
    ['7,5', 7.5],
    ['7.5', 7.5],
  ])('reads %j as %d', (raw, expected) => {
    expect(parseDecimal(raw, 'fr-FR')).toBe(expected)
  })
})

describe('formatNumberInput', () => {
  // An hours value that is no short decimal (7:20 is 7.333…) starts as the
  // duration it came from, not as fifteen decimal places.
  it.each([
    [7.5, '7,5'],
    [8, '8'],
    [7.25, '7,25'],
    [7 + 20 / 60, '7:20'],
    // MariaDB keeps contract hours as a single-precision float: 7:20 comes back
    // as 7.33333.
    [7.33333, '7:20'],
    [1.41667, '1:25'],
    [0.1, '0,1'],
    [7.3333, '7,3333'],
  ])('writes the hours %d under de-DE as %j', (value, expected) => {
    expect(formatNumberInput(value, 'de-DE', 'hours')).toBe(expected)
  })

  it.each([
    [7.5, 'de-DE', '7,5'],
    [7.5, 'en-US', '7.5'],
    [8, 'de-DE', '8'],
    [1234.5, 'de-DE', '1234,5'],
  ])('writes %d under %s as %j', (value, locale, expected) => {
    expect(formatNumberInput(value, locale)).toBe(expected)
  })

  // The text an input starts with must read back as the stored value: a dot
  // notation "1.125" would read as 1125 under de-DE.
  it.each(['de-DE', 'en-US', 'de-CH', 'fr-FR'])('round-trips stored values under %s', (locale) => {
    for (const value of [1.125, 0.125, 1234.5, 7.333333333333333, 7 + 20 / 60, 7.33333, 7.3333, 1000, 0, -2.5]) {
      expect(parseNumberField(formatNumberInput(value, locale), undefined, locale)).toBe(value)
      // An hours value may start as the duration of the stored float's minute.
      expect(parseNumberField(formatNumberInput(value, locale, 'hours'), 'hours', locale)).toBeCloseTo(value, 4)
    }
  })
})

describe('parseDuration', () => {
  it.each([
    ['7:30', 7.5],
    ['07:30', 7.5],
    ['0:45', 0.75],
    ['7:00', 7],
    ['7h30', 7.5],
    ['7h 30m', 7.5],
    ['7 h 30 min', 7.5],
    ['7H30M', 7.5],
    ['7h30min', 7.5],
    ['30m', 0.5],
    ['45 min', 0.75],
    ['7h', 7],
    [' 7h ', 7],
    ['7:20', 7 + 20 / 60],
    // Minutes alone take any count.
    ['60m', 1],
    ['90m', 1.5],
    ['120 min', 2],
    // A decimal before h, in the locale's notation or the habit one.
    ['7,5 h', 7.5],
    ['7.5h', 7.5],
    ['0,25h', 0.25],
  ])('reads %j as %d hours under de-DE', (raw, expected) => {
    expect(parseDuration(raw, 'de-DE')).toBe(expected)
  })

  it.each([
    ['7.5h', 7.5],
    ['7,5h', 7.5],
    ['90 min', 1.5],
  ])('reads %j as %d hours under en-US', (raw, expected) => {
    expect(parseDuration(raw, 'en-US')).toBe(expected)
  })

  // Minutes after hours stay 0-59, and a decimal hour takes no minutes.
  it.each(['7:60', '7:5', '7:300', '7:75', '7h 60m', '7h 75m', '7h75', '7.5h 30m', '7,5h30', ':30', 'h', 'm', '7 30', '-7:30', '7', '7,5', '7m 30h', '7,5,1h', '1e3h'])('rejects %j', (raw) => {
    expect(parseDuration(raw, 'de-DE')).toBeNull()
  })
})

describe('parseNumberField', () => {
  // An emptied number field means 0; anything else reads as parseDecimal does.
  it.each([
    ['', 0],
    ['  ', 0],
    ['7,5', 7.5],
    ['7h', null],
    ['7:30', null],
  ])('reads %j as %s without a unit', (raw, expected) => {
    expect(parseNumberField(raw, undefined, 'de-DE')).toBe(expected)
  })

  // An hours field takes a duration as well as a decimal number of hours.
  it.each([
    ['', 0],
    ['7:30', 7.5],
    ['7h 30m', 7.5],
    ['7,5', 7.5],
    ['7.5', 7.5],
    ['7h', 7],
    ['90m', 1.5],
    ['7,5 h', 7.5],
    ['7:75', null],
    ['7x', null],
  ])('reads %j as %s in an hours field', (raw, expected) => {
    expect(parseNumberField(raw, 'hours', 'de-DE')).toBe(expected)
  })

  it('reads under the browser language when no locale is given', () => {
    // jsdom's navigator.language is en-US: the comma is the group separator.
    expect(navigator.language).toBe('en-US')
    expect(parseNumberField('1,000')).toBe(1000)
  })
})

describe('formatNumberDisplay', () => {
  it.each([
    [1.125, 'de-DE', '1,125'],
    [1, 'de-DE', '1,0'],
    [1000, 'de-DE', '1.000,0'],
    [0, 'de-DE', '0,0'],
    // A nonzero value never shows as zero: it keeps enough significant digits.
    [0.0000001, 'de-DE', '0,0000001'],
    [-0.0000001, 'de-DE', '-0,0000001'],
    [0.00000012345, 'en-US', '0.00000012345'],
  ])('shows %d under %s as %j', (value, locale, expected) => {
    expect(formatNumberDisplay(value, locale)).toBe(expected)
  })
})

describe('formatHoursDisplay', () => {
  it.each([
    [8, '08:00'],
    [7.5, '07:30'],
    [7.33333, '07:20'],
    [7.999, '08:00 (7,999)'],
    [0.001, '00:00 (0,001)'],
  ])('shows %d hours as %j under de-DE', (hours, expected) => {
    expect(formatHoursDisplay(hours, 'de-DE')).toBe(expected)
  })
})

describe('describeNumber', () => {
  it.each([
    ['7:30', 'de-DE', '07:30'],
    ['7,5', 'de-DE', '07:30'],
    ['7.5', 'en-US', '07:30'],
    ['7:20', 'de-DE', '07:20'],
    ['30m', 'de-DE', '00:30'],
    ['8', 'de-DE', '08:00'],
    // 7:20 as the database returns it: within a thousandth of a minute.
    ['7,33333', 'de-DE', '07:20'],
  ])('describes the hours %j under %s as %j', (raw, locale, expected) => {
    expect(describeNumber(raw, 'hours', locale)).toEqual({ state: 'ok', text: expected })
  })

  // Hours that are no whole minute keep their decimal beside the rounded
  // duration, so the echo does not hide what is saved.
  it.each([
    ['7,999', 'de-DE', '08:00', '7,999'],
    ['7.999', 'en-US', '08:00', '7.999'],
    ['7,3333', 'de-DE', '07:20', '7,3333'],
    ['0,001', 'de-DE', '00:00', '0,001'],
  ])('describes the hours %j under %s as %j with the decimal %j', (raw, locale, text, exact) => {
    expect(describeNumber(raw, 'hours', locale)).toEqual({ state: 'ok', text, exact })
  })

  it.each([
    ['1,5', 'de-DE', '1,5'],
    ['1', 'de-DE', '1,0'],
    // Grouped input shows its fraction, so "1.000" is not echoed as "1.000".
    ['1.000', 'de-DE', '1.000,0'],
    ['1.5', 'en-US', '1.5'],
    ['1,000', 'en-US', '1,000.0'],
    ['0,125', 'de-DE', '0,125'],
  ])('describes the number %j under %s as %j', (raw, locale, expected) => {
    expect(describeNumber(raw, undefined, locale)).toEqual({ state: 'ok', text: expected })
  })

  it('describes empty input as empty and text that is not a number as invalid', () => {
    expect(describeNumber('  ', 'hours', 'de-DE')).toEqual({ state: 'empty' })
    expect(describeNumber('7:75', 'hours', 'de-DE')).toEqual({ state: 'invalid' })
    expect(describeNumber('abc', undefined, 'de-DE')).toEqual({ state: 'invalid' })
  })
})
