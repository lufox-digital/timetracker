/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

// A plain decimal with a point or a comma as the separator: "7", "7.5", "7,5",
// ",5", "-1,5". No thousands separators and no exponent, so "1.000,5" and "1e3"
// are refused rather than misread.
const DECIMAL = /^-?(?:\d+(?:[.,]\d*)?|[.,]\d+)$/

/**
 * Reads a number typed with a decimal point or a German decimal comma (#1075).
 * Returns null for empty or non-numeric input, so the caller can flag it
 * instead of saving 0 or NaN.
 */
export function parseDecimal(raw: string): number | null {
  const trimmed = raw.trim()
  if (!DECIMAL.test(trimmed)) {
    return null
  }

  return Number(trimmed.replace(',', '.'))
}

/**
 * Reads a number field: empty means 0, anything else as parseDecimal, so text
 * that is not a number is null.
 */
export function parseNumberField(raw: string): number | null {
  return raw.trim() === '' ? 0 : parseDecimal(raw)
}
