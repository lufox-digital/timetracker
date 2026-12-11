/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { createSignal } from 'solid-js'

/**
 * Row saves that failed after their grid was left (#1096). A grid saves an
 * unsaved row when it unmounts (navigation to another page, another admin
 * entity), and by then the page that would show the row's error is gone; the
 * layout shows these messages instead, on whatever page the user is on, until
 * they are dismissed.
 */
const [notices, setNotices] = createSignal<string[]>([])

export { notices as gridLeaveNotices }

/** Show one failed save; several can pile up (one per row). */
export function reportGridLeaveFailure(message: string): void {
  setNotices((shown) => [...shown, message])
}

/** Hide every shown message. */
export function dismissGridLeaveNotices(): void {
  setNotices([])
}

// While a grid that was left still has a save to send (an edit made during a
// save that was running then), a reload or a closed tab would drop it: the
// browser asks first, as the grid itself did.
let leaveHolds = 0
const askBeforeLeaving = (event: BeforeUnloadEvent): void => {
  event.preventDefault()
}

/** Hold the page until the returned release is called (once is enough). */
export function holdGridLeave(): () => void {
  if (leaveHolds++ === 0) {
    window.addEventListener('beforeunload', askBeforeLeaving)
  }
  let released = false

  return () => {
    if (!released) {
      released = true
      if (--leaveHolds === 0) {
        window.removeEventListener('beforeunload', askBeforeLeaving)
      }
    }
  }
}
