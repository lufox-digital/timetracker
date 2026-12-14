/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { afterEach, beforeEach, describe, expect, it } from 'vitest'

import { focusReturnTarget, trackDialogOpen } from './dialogFocus'

let main: HTMLElement
let origin: HTMLButtonElement

beforeEach(() => {
  main = document.createElement('main')
  main.id = 'main-content'
  main.tabIndex = -1
  origin = document.createElement('button')
  origin.textContent = 'origin'
  document.body.append(main, origin)
})
afterEach(() => {
  trackDialogOpen('a', false)
  trackDialogOpen('b', false)
  document.body.replaceChildren()
})

/** A stand-in for an open Ark dialog with a focused control inside. */
function openDialogWithFocus(): HTMLElement {
  const dialog = document.createElement('div')
  dialog.setAttribute('role', 'dialog')
  const input = document.createElement('input')
  dialog.append(input)
  document.body.append(dialog)
  input.focus()

  return dialog
}

describe('dialog focus return', () => {
  it('returns the element that had focus before the dialog opened', () => {
    origin.focus()
    trackDialogOpen('a', true)
    openDialogWithFocus()
    expect(focusReturnTarget()).toBe(origin)
  })

  it('falls back to #main-content when the dialog was opened from <body>', () => {
    (document.activeElement as HTMLElement | null)?.blur()
    expect(document.activeElement).toBe(document.body)
    trackDialogOpen('a', true)
    openDialogWithFocus()
    expect(focusReturnTarget()).toBe(main)
  })

  it('falls back to #main-content when the remembered element left the page', () => {
    origin.focus()
    trackDialogOpen('a', true)
    openDialogWithFocus()
    origin.remove()
    expect(focusReturnTarget()).toBe(main)
  })

  it('keeps the first origin when a second dialog opens from the first', () => {
    origin.focus()
    trackDialogOpen('a', true)
    openDialogWithFocus()
    // The palette runs "shortcuts": the second dialog opens while focus is in the first.
    trackDialogOpen('b', true)
    trackDialogOpen('a', false)
    expect(focusReturnTarget()).toBe(origin)
  })

  it('records a new origin once every dialog has closed', () => {
    origin.focus()
    trackDialogOpen('a', true)
    trackDialogOpen('a', false)
    const other = document.createElement('button')
    document.body.append(other)
    other.focus()
    trackDialogOpen('b', true)
    openDialogWithFocus()
    expect(focusReturnTarget()).toBe(other)
  })
})
