/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { expect } from 'vitest'

/**
 * A button whose own request is running carries aria-disabled, never the
 * disabled attribute: disabling the button that holds the keyboard focus drops
 * the focus to <body> (WCAG 2.2 SC 2.4.3).
 */
export function expectBusyButtonKeepsFocus(button: HTMLElement): void {
  expect(button).toHaveAttribute('aria-disabled', 'true')
  expect(button).not.toBeDisabled()
}

/** A request that never answers, so the in-flight state can be observed. */
export function never<T>(): Promise<T> {
  return new Promise<T>(() => {})
}
