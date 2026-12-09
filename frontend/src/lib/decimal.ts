/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { formatMinutes } from './format'

/** What a number field holds: a plain number, or hours that also take a
 *  duration ("7:30", "7h 30m"). The stored value is a decimal number either way. */
export type NumberUnit = 'hours'

/** The locale number fields are read and written in: the browser's language. */
export function inputLocale(): string {
  return typeof navigator !== 'undefined' && navigator.language !== '' ? navigator.language : 'en'
}

// Characters a user types for a locale's group separator. Intl gives U+2019 or
// an apostrophe for de-CH and a (narrow) no-break space for fr or ru, while a
// keyboard gives an apostrophe and a plain space.
const APOSTROPHES = '\'’'
const SPACES = '   '

const escapeClass = (chars: string): string => chars.replace(/[\\\]^-]/g, '\\$&')

interface LocaleReading {
  decimal: string
  pattern: RegExp
  groups: RegExp
}

const readings = new Map<string, LocaleReading>()

function localeReading(locale: string): LocaleReading {
  const cached = readings.get(locale)
  if (cached !== undefined) {
    return cached
  }
  const parts = new Intl.NumberFormat(locale).formatToParts(1234567.5)
  const decimal = parts.find((part) => part.type === 'decimal')?.value ?? '.'
  const group = parts.find((part) => part.type === 'group')?.value ?? ''
  const groupChars = group === '' ? '' : APOSTROPHES.includes(group) ? APOSTROPHES : SPACES.includes(group) ? SPACES : group
  const d = '[' + escapeClass(decimal) + ']'
  // Plain digits, or digits grouped in threes whose first group does not start
  // with 0 ("0.500" is no grouping); then an optional fraction.
  const integer = groupChars === '' ? '\\d+' : '(?:\\d+|[1-9]\\d{0,2}(?:[' + escapeClass(groupChars) + ']\\d{3})+)'
  const pattern = new RegExp('^-?(?:' + integer + '(?:' + d + '\\d*)?|' + d + '\\d+)$')
  const reading = { decimal, pattern, groups: new RegExp('[' + escapeClass(groupChars === '' ? ' ' : groupChars) + ']', 'g') }
  readings.set(locale, reading)

  return reading
}

// A plain decimal with a point or a comma as the separator: "7", "7.5", "7,5",
// ",5", "-1,5". The habit reading for input the locale does not read: no
// grouping and no exponent, so "1e3" and "7,5,1" are refused rather than misread.
const HABIT_DECIMAL = /^-?(?:\d+(?:[.,]\d*)?|[.,]\d+)$/

/**
 * Reads a number by the locale: the locale's decimal separator, and its group
 * separator only in groups of three ("1.000,5" under de, "1,000.5" under en,
 * "1'000" under de-CH). Input the locale does not read but that is a plain
 * decimal with "." or "," ("7.5" under de, "7,5" under en) reads as that
 * decimal, so habit input never becomes a wrong value (#1075). Returns null for
 * empty or non-numeric input, so the caller can flag it instead of saving 0 or
 * NaN.
 */
export function parseDecimal(raw: string, locale: string = inputLocale()): number | null {
  const trimmed = raw.trim()
  const reading = localeReading(locale)
  if (reading.pattern.test(trimmed)) {
    return Number(trimmed.replace(reading.groups, '').replace(reading.decimal, '.'))
  }
  if (HABIT_DECIMAL.test(trimmed)) {
    return Number(trimmed.replace(',', '.'))
  }

  return null
}

// "7:30" (two-digit minutes), or hours and minutes with units: "7h", "7h30",
// "7h 30m", "7 h 30 min", "7,5 h" (a decimal hour, without minutes), "90m".
const COLON_DURATION = /^(\d+):(\d{2})$/
const UNIT_DURATION = /^(?:(\d[\d.,]*|[.,]\d+)\s*h(?:\s*(\d+)\s*(?:m|min)?)?|(\d+)\s*(?:m|min))$/i

/** Reads a duration as decimal hours ("7:30" is 7.5, "90m" is 1.5); null when
 *  the text is no duration, minutes after hours are not 0-59, or a decimal hour
 *  ("7,5 h", read like parseDecimal) is followed by minutes. */
export function parseDuration(raw: string, locale: string = inputLocale()): number | null {
  const trimmed = raw.trim()
  const colon = trimmed.match(COLON_DURATION)
  if (colon !== null) {
    const minutes = Number(colon[2])

    return minutes > 59 ? null : Number(colon[1]) + minutes / 60
  }
  const units = trimmed.match(UNIT_DURATION)
  if (units === null) {
    return null
  }
  if (units[3] !== undefined) {
    return Number(units[3]) / 60
  }
  const hours = parseDecimal(units[1] ?? '', locale)
  if (hours === null) {
    return null
  }
  if (units[2] === undefined) {
    return hours
  }
  const minutes = Number(units[2])

  return minutes > 59 || !Number.isInteger(hours) ? null : hours + minutes / 60
}

/**
 * Reads a number field: empty means 0; an hours field takes a duration or a
 * number; anything else as parseDecimal, so text that is not a number is null.
 */
export function parseNumberField(raw: string, unit?: NumberUnit, locale: string = inputLocale()): number | null {
  if (raw.trim() === '') {
    return 0
  }

  return (unit === 'hours' ? parseDuration(raw, locale) : null) ?? parseDecimal(raw, locale)
}

/**
 * The text a number field starts with: the stored value with the locale's
 * decimal separator and no grouping, so it reads back as the same value. Hours
 * that are no short decimal but within a thousandth of a minute of a whole
 * minute start as that duration: 7:20 is 7.333…, and the database, which keeps
 * contract hours as a single-precision float, returns it as 7.33333.
 */
export function formatNumberInput(value: unknown, locale: string = inputLocale(), unit?: NumberUnit): string {
  if (typeof value !== 'number') {
    return String(value ?? '')
  }
  const decimal = String(value).replace('.', localeReading(locale).decimal)
  if (unit === 'hours' && value >= 0 && (decimal.split(localeReading(locale).decimal)[1]?.length ?? 0) > 2) {
    const minutes = Math.round(value * 60)
    if (Math.abs(value * 60 - minutes) < 0.001) {
      return Math.floor(minutes / 60) + ':' + String(minutes % 60).padStart(2, '0')
    }
  }

  return decimal
}

/** An example value for a field's placeholder and error message. */
export function numberExample(unit?: NumberUnit, locale: string = inputLocale()): string {
  return unit === 'hours' ? '7:30' : formatNumberInput(1.5, locale)
}

/** A number in the browser notation with at least one fraction digit, so
 *  "1.000" shows as "1.000,0" under de rather than repeating the ambiguity. A
 *  nonzero value too small for six fraction digits keeps its significant
 *  digits ("0,0000001") instead of showing as zero. */
export function formatNumberDisplay(value: number, locale: string = inputLocale()): string {
  // Six fraction digits round anything below half a millionth to zero.
  const options = value !== 0 && Math.abs(value) < 0.0000005 ? { maximumSignificantDigits: 6 } : { minimumFractionDigits: 1, maximumFractionDigits: 6 }

  return new Intl.NumberFormat(locale, options).format(value)
}

/** The decimal hours in the browser notation when they are no whole minute,
 *  else null. A thousandth of a minute counts as whole, so 7.33333 (7:20 as the
 *  database's single-precision float returns it) is 7:20, but 7.999 is not 8:00. */
export function subMinuteHours(hours: number, locale: string = inputLocale()): string | null {
  const minutes = hours * 60

  return Math.abs(minutes - Math.round(minutes)) < 0.001 ? null : formatNumberDisplay(hours, locale)
}

/** Decimal hours as HH:MM like the worklog's duration column, to the nearest
 *  minute: 7.33333 is "07:20". Hours that are no whole minute keep their
 *  decimal beside it, "08:00 (7,999)", so the list does not hide what is stored. */
export function formatHoursDisplay(hours: number, locale: string = inputLocale()): string {
  const exact = subMinuteHours(hours, locale)

  return formatMinutes(Math.round(hours * 60)) + (exact === null ? '' : ' (' + exact + ')')
}

/** `exact`: for hours that are no whole minute, the decimal the HH:MM `text` rounds. */
export type NumberDescription = { state: 'empty' } | { state: 'invalid' } | { state: 'ok'; text: string; exact?: string }

/**
 * What a number field recognizes in its text, for the echo beside it: hours as
 * HH:MM like the worklog's duration column; a number in the locale's notation
 * with at least one fraction digit, so "1.000" is echoed as "1.000,0" rather
 * than repeating the ambiguity.
 */
export function describeNumber(raw: string, unit?: NumberUnit, locale: string = inputLocale()): NumberDescription {
  if (raw.trim() === '') {
    return { state: 'empty' }
  }
  const value = parseNumberField(raw, unit, locale)
  if (value === null) {
    return { state: 'invalid' }
  }
  if (unit !== 'hours') {
    return { state: 'ok', text: formatNumberDisplay(value, locale) }
  }
  const text = formatMinutes(Math.round(value * 60))
  const exact = subMinuteHours(value, locale)

  return exact === null ? { state: 'ok', text } : { state: 'ok', text, exact }
}
