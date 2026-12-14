/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

// Where focus goes when a dialog without a trigger button closes (the command
// palette, the shortcuts dialog). Ark's dialog returns focus to whatever was
// focused when its focus trap started; for these dialogs that can be another
// dialog's input that is gone by then (palette → shortcuts), or <body>. So the
// element focused before the FIRST of them opened is recorded here, and both
// dialogs hand it to Ark as finalFocusEl (WCAG 2.4.3).

const openDialogs = new Set<string>()
let origin: Element | null = null

/** Record that a trigger-less dialog opened or closed. Opening the first one
 *  remembers the focused element; a second dialog opened from the first keeps it. */
export function trackDialogOpen(id: string, open: boolean): void {
  if (open) {
    if (openDialogs.size === 0) {
      origin = document.activeElement
    }
    openDialogs.add(id)
  } else {
    openDialogs.delete(id)
  }
}

/** The element to focus when such a dialog closes: the remembered element while
 *  it is still in the page, else #main-content. */
export function focusReturnTarget(): HTMLElement | null {
  if (origin instanceof HTMLElement && origin !== document.body && origin.isConnected) {
    return origin
  }

  return document.getElementById('main-content')
}
