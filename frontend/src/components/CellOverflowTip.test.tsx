/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { cleanup, fireEvent, render, screen } from '@solidjs/testing-library'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { CellOverflowTip } from './CellOverflowTip'

const ROW = 45
const TIP = 57

// jsdom has no layout: two stacked cells of ROW px, and a tip of TIP px that
// stands where its inline style puts it.
function stubLayout(firstRowTop: number): void {
  vi.spyOn(HTMLElement.prototype, 'scrollWidth', 'get').mockReturnValue(500)
  vi.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockReturnValue(200)
  vi.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockReturnValue(TIP)
  vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(400)
  vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function rect(this: HTMLElement) {
    if (this.classList.contains('cell-full-tip')) {
      return new DOMRect(Number.parseFloat(this.style.left), Number.parseFloat(this.style.top), Number.parseFloat(this.style.width) || 400, TIP)
    }

    return new DOMRect(20, firstRowTop + (this.textContent === 'second' ? ROW : 0), 200, ROW)
  })
}

const tip = (): HTMLElement | null => document.querySelector('.cell-full-tip')

function hover(name: string, firstRowTop: number): void {
  const row = name === 'second' ? 1 : 0
  fireEvent.mouseMove(screen.getByRole('gridcell', { name }), { clientX: 60, clientY: firstRowTop + ROW * (row + 0.5) })
}

function renderGrid(): void {
  render(() => (
    <>
      <table role="grid">
        <tbody>
          <tr><td role="gridcell" tabindex="-1" data-col-key="name">first</td></tr>
          <tr><td role="gridcell" tabindex="-1" data-col-key="name">second</td></tr>
        </tbody>
      </table>
      <CellOverflowTip cellSelector="td[data-col-key]" textFor={(cell) => `full ${cell.textContent}`} />
    </>
  ))
}

describe('CellOverflowTip', () => {
  beforeEach(() => { vi.stubGlobal('innerHeight', 800) })
  afterEach(() => {
    cleanup()
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  it.each([
    ['in the middle of the window', 300],
    ['at the bottom of the window', 800 - 2 * ROW],
    ['at the top of the window', 0],
  ])('shows the text of the row the pointer is on, %s', (_where, top) => {
    stubLayout(top)
    renderGrid()

    hover('first', top)
    expect(tip()).toHaveTextContent('full first')
    hover('second', top)
    expect(tip()).toHaveTextContent('full second')
    hover('first', top)
    expect(tip()).toHaveTextContent('full first')
  })

  it('stays while the pointer moves over it', () => {
    stubLayout(300)
    renderGrid()
    hover('first', 300)

    const box = tip()!.getBoundingClientRect()
    fireEvent.mouseMove(document.body, { clientX: box.left + 5, clientY: box.bottom - 2 })
    expect(tip()).toHaveTextContent('full first')
    fireEvent.mouseMove(document.body, { clientX: box.left + 5, clientY: box.bottom + 5 })
    expect(tip()).toBeNull()
  })

  it('stays within the column of a hovered cell', () => {
    stubLayout(300)
    renderGrid()
    hover('first', 300)

    expect(tip()!.getBoundingClientRect().right).toBe(20 + 200)
  })

  it('leaves a focused cell visible', () => {
    stubLayout(300)
    renderGrid()

    screen.getByRole('gridcell', { name: 'first' }).focus()
    expect(tip()).toHaveTextContent('full first')
    expect(tip()!.getBoundingClientRect().top).toBeGreaterThanOrEqual(300 + ROW - 1)
  })
})
