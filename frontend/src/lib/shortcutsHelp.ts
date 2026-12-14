/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { createSignal } from 'solid-js'

import { trackDialogOpen } from './dialogFocus'

// Module-singleton open state for the ?-triggered keyboard-shortcuts dialog,
// mirroring commandPalette.ts. header.ts flips it on `?`; ShortcutsDialog reads
// it; the command palette offers it as an explicit entry too.
const [shortcutsHelpOpen, setShortcutsHelpSignal] = createSignal(false)

export { shortcutsHelpOpen }

export function setShortcutsHelpOpen(open: boolean): void {
  trackDialogOpen('shortcuts-help', open)
  setShortcutsHelpSignal(open)
}
