/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { cleanup, fireEvent, render, screen } from '@solidjs/testing-library'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { CellOverflowTip } from './CellOverflowTip'

const ROW = 45
const TIP = 57

interface Layout {
  cellLeft?: number
  /** Height of the tip at a given width. */
  tipHeight?: (width: number) => number
  /** The tip's content is taller than the tip may become. */
  tipScrolls?: boolean
}

// jsdom has no layout: two stacked cells of ROW px, 200 px wide, in a scroll area
// from 10 to 610 px whose last 100 px are the sticky actions column, and a tip
// that stands where its inline style puts it.
function stubLayout(firstRowTop: number, { cellLeft = 20, tipHeight = () => TIP, tipScrolls = false }: Layout = {}): void {
  const tipWidth = (el: HTMLElement): number => Number.parseFloat(el.style.width) || 400
  const isTip = (el: HTMLElement): boolean => el.classList.contains('cell-full-tip')
  vi.spyOn(HTMLElement.prototype, 'scrollWidth', 'get').mockReturnValue(500)
  vi.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockImplementation(function width(this: HTMLElement) {
    return this.classList.contains('table-scroll') ? 600 : 200
  })
  vi.spyOn(HTMLElement.prototype, 'scrollHeight', 'get').mockImplementation(function height(this: HTMLElement) {
    return isTip(this) && tipScrolls ? 900 : 0
  })
  vi.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockImplementation(function height(this: HTMLElement) {
    return tipHeight(tipWidth(this))
  })
  vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockImplementation(function width(this: HTMLElement) {
    return tipWidth(this)
  })
  vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function rect(this: HTMLElement) {
    if (isTip(this)) {
      return new DOMRect(Number.parseFloat(this.style.left), Number.parseFloat(this.style.top), tipWidth(this), tipHeight(tipWidth(this)))
    }
    if (this.classList.contains('table-scroll')) {
      return new DOMRect(10, 0, 600, 800)
    }
    const top = firstRowTop + (this.closest('tr')?.textContent?.includes('second') ? ROW : 0)

    return this.classList.contains('admin-row-actions') ? new DOMRect(510, top, 100, ROW) : new DOMRect(cellLeft, top, 200, ROW)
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
      <div class="table-scroll">
        <table role="grid">
          <tbody>
            <tr><td role="gridcell" tabindex="-1" data-col-key="name">first</td><td class="admin-row-actions" /></tr>
            <tr><td role="gridcell" tabindex="-1" data-col-key="name">second</td><td class="admin-row-actions" /></tr>
          </tbody>
        </table>
      </div>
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

  it.each([
    ['cut off on the left', -120, 10, 80],
    ['partly under the actions column', 400, 400, 510],
  ])('covers only the visible part of a cell %s', (_where, cellLeft, left, right) => {
    stubLayout(300, { cellLeft })
    renderGrid()
    hover('first', 300)

    const box = tip()!.getBoundingClientRect()
    expect([box.left, box.right]).toEqual([left, right])
  })

  it('becomes wider before it reaches the middle of the next row', () => {
    stubLayout(300, { cellLeft: 200, tipHeight: (width) => Math.ceil(800 / width) * 20 + 16 })
    renderGrid()
    hover('first', 300)

    const box = tip()!.getBoundingClientRect()
    expect(box.bottom).toBeLessThanOrEqual(300 + 1.5 * ROW)
    expect(box.width).toBeGreaterThan(200)
    // Both neighbours lose the same part, unless the grid ends there.
    expect(box.left - 200).toBeCloseTo(400 - box.right)
  })

  it.each([
    ['ends where the column starts', 510],
    ['lies behind the column', 530],
  ])('hides when the cell is scrolled under the actions column and %s', (_where, cellLeft) => {
    let reads = 0
    const tipHeight = (width: number): number => {
      reads += 1
      if (reads > 1000) {
        throw new Error('the width search does not end')
      }

      return Math.ceil(8000 / width) * 20 + 16
    }
    stubLayout(300, { tipHeight })
    renderGrid()
    hover('first', 300)
    expect(tip()).not.toBeNull()

    vi.restoreAllMocks()
    stubLayout(300, { cellLeft, tipHeight })
    fireEvent.scroll(document.querySelector('.table-scroll')!)
    expect(tip()).toBeNull()
    expect(reads).toBeLessThan(100)
  })

  it('stays dismissed under the pointer when the focus moves to another cell', () => {
    stubLayout(300)
    renderGrid()
    hover('first', 300)
    fireEvent.keyDown(document.body, { key: 'Escape' })
    screen.getByRole('gridcell', { name: 'second' }).focus()

    hover('first', 300)
    expect(tip()).toHaveTextContent('full second')
  })

  it('leaves the cell free when the text has to be scrolled', () => {
    stubLayout(300, { tipScrolls: true })
    renderGrid()
    hover('first', 300)

    expect(tip()!.style.pointerEvents).toBe('auto')
    expect(tip()!.getBoundingClientRect().top).toBeGreaterThanOrEqual(300 + ROW - 1)
  })

  it('follows the pointer again after the cell got the focus back', () => {
    stubLayout(300)
    renderGrid()
    hover('first', 300)
    fireEvent.keyDown(document.body, { key: 'Escape' })
    screen.getByRole('gridcell', { name: 'first' }).focus()

    hover('first', 300)
    hover('second', 300)
    expect(tip()).toHaveTextContent('full second')
  })

  it('uncovers a clicked cell when the pointer leaves the grid', () => {
    stubLayout(300)
    renderGrid()
    hover('first', 300)
    fireEvent.pointerDown(screen.getByRole('gridcell', { name: 'first' }))
    screen.getByRole('gridcell', { name: 'first' }).focus()
    expect(tip()!.getBoundingClientRect().top).toBeLessThan(300)

    fireEvent.mouseMove(document.body, { clientX: 700, clientY: 700 })
    expect(tip()!.getBoundingClientRect().top).toBeGreaterThanOrEqual(300 + ROW - 1)
  })

  it('uncovers a hovered cell that is reached with the keyboard', () => {
    stubLayout(300)
    renderGrid()
    hover('first', 300)
    fireEvent.keyDown(document.body, { key: 'ArrowUp' })
    screen.getByRole('gridcell', { name: 'first' }).focus()

    expect(tip()!.getBoundingClientRect().top).toBeGreaterThanOrEqual(300 + ROW - 1)
  })

  it('leaves a focused cell visible', () => {
    stubLayout(300)
    renderGrid()

    screen.getByRole('gridcell', { name: 'first' }).focus()
    expect(tip()).toHaveTextContent('full first')
    expect(tip()!.getBoundingClientRect().top).toBeGreaterThanOrEqual(300 + ROW - 1)
  })
})
