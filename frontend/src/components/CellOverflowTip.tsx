/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { createSignal, onCleanup, onMount, Show } from 'solid-js'
import { Portal } from 'solid-js/web'

/** The widest a hover tip may become, in px; `.cell-full-tip` caps it at 36rem. */
const MAX_WIDTH = 576

/** In how many steps the search for a hover tip's width goes from the cell's width to the widest. */
const WIDTH_STEPS = 12

/** Whether a grid cell (or a chip label inside it) cuts its content off. */
function isTruncated(cell: HTMLElement): boolean {
  if (cell.scrollWidth > cell.clientWidth + 1) {
    return true
  }

  return Array.from(cell.querySelectorAll<HTMLElement>('.tag-label')).some((label) => label.scrollWidth > label.clientWidth + 1)
}

/**
 * Shows the full value of a truncated admin grid cell (#1027) on pointer hover
 * AND keyboard focus. Esc dismisses it, the pointer can move onto it without it
 * closing (WCAG 1.4.13), and it is aria-hidden: assistive technology reads the
 * full value from the cell itself. Portalled to <body> so the grid's scroll
 * container cannot clip it.
 *
 * On hover it lies over the visible part of its own cell, so that the pointer
 * reaches the next row or column without crossing it. A long text makes it wider
 * before it would reach the middle of the next row. On focus, and for a text that
 * has to be scrolled, it stands below the cell: the focus ring stays visible and
 * the cell can be clicked.
 */
export function CellOverflowTip(props: Readonly<{
  /** Cells that may carry a tip (`td[data-col-key]` inside this grid). */
  cellSelector: string
  /** The full display text of a cell, e.g. chip labels joined with ", ". */
  textFor: (cell: HTMLElement) => string
}>) {
  const [text, setText] = createSignal('')
  const [position, setPosition] = createSignal({ left: 0, top: 0 })
  const [width, setWidth] = createSignal<string>()
  // The tip lets clicks through to the grid unless its own content has to be
  // scrolled (a very long value), when it needs the pointer.
  const [interactive, setInteractive] = createSignal(false)
  let tip: HTMLDivElement | undefined
  let current: HTMLElement | null = null
  let hovered = false // the pointer is on the cell (tip over it), else focus (tip below)
  let byPointer = false // the last input was a pointer press, so a focus comes from a click
  // A cell whose tip was dismissed with Escape: it stays dismissed until the
  // pointer leaves that cell (WCAG 1.4.13, dismissible), so a small pointer
  // movement inside the cell does not bring the tip back over the next row.
  let dismissed: HTMLElement | null = null

  function hide(): void {
    current = null
    setText('')
  }

  function place(cell: HTMLElement): void {
    const rect = cell.getBoundingClientRect()
    const area = visibleArea(cell)
    const left = Math.max(rect.left, area.left)
    // The width is set before the tip is measured.
    const own = Math.min(rect.right, area.right) - left
    setWidth(hovered ? `${own}px` : undefined)
    const widest = Math.min(MAX_WIDTH, area.right - area.left)
    for (let step = 1; hovered && own < widest && step <= WIDTH_STEPS && (tip?.offsetHeight ?? 0) > 2 * rect.height; step += 1) {
      setWidth(`${own + ((widest - own) * step) / WIDTH_STEPS}px`)
    }
    const tipWidth = tip?.offsetWidth ?? 0
    const height = tip?.offsetHeight ?? 0
    const scrolls = tip !== undefined && tip.scrollHeight > tip.clientHeight + 1
    let top: number
    if (hovered && !scrolls) {
      top = Math.max(8, Math.min(rect.top + (rect.height - height) / 2, window.innerHeight - height - 8))
    } else {
      // Overlap the cell's edge by a pixel: a gap would lie over the next row, and
      // a pointer crossing it would re-target the tip before reaching it (1.4.13).
      top = rect.bottom - 1
      if (top + height > window.innerHeight - 8) {
        top = Math.max(8, rect.top - height + 1)
      }
    }
    // A wider tip grows to both sides, so that it covers little of each neighbour.
    const start = hovered ? left - (tipWidth - own) / 2 : left
    setPosition({ left: Math.max(area.left, Math.min(start, area.right - tipWidth)), top })
    setInteractive(scrolls)
  }

  // The horizontal range in which the cell can be seen: the grid's scroll area
  // without its sticky actions column, within the window.
  function visibleArea(cell: HTMLElement): { left: number; right: number } {
    const scroller = cell.closest('.table-scroll')
    const scrollerLeft = scroller?.getBoundingClientRect().left ?? 0
    const actions = cell.closest('tr')?.querySelector('.admin-row-actions')?.getBoundingClientRect()

    return {
      left: Math.max(8, scrollerLeft),
      right: Math.min(window.innerWidth - 8, actions?.left ?? Infinity, scroller === null ? Infinity : scrollerLeft + scroller.clientWidth),
    }
  }

  // Whether the pointer is over the tip. Decided from coordinates, not from the
  // event target: the tip normally lets the pointer through to the row beneath.
  function pointerOnTip(event: MouseEvent): boolean {
    if (tip === undefined || current === null) {
      return false
    }
    const box = tip.getBoundingClientRect()

    return event.clientX >= box.left && event.clientX <= box.right && event.clientY >= box.top && event.clientY <= box.bottom
  }

  // A cell scrolled out of the grid's visible area, or under its actions column,
  // takes its tip along.
  function cellVisible(cell: HTMLElement): boolean {
    const scroller = cell.closest('.table-scroll')?.getBoundingClientRect()
    const area = visibleArea(cell)
    const rect = cell.getBoundingClientRect()

    return rect.right > area.left && rect.left < area.right
      && (scroller === undefined || (rect.bottom > scroller.top && rect.top < scroller.bottom))
  }

  function show(cell: HTMLElement, onCell: boolean): void {
    if (cell.hasAttribute('data-inline-editing') || !isTruncated(cell)) {
      hide()

      return
    }
    const value = props.textFor(cell).trim()
    if (value === '') {
      hide()

      return
    }
    // A click focuses the cell the pointer is on: the tip stays where it is.
    hovered = onCell || (byPointer && hovered && cell === current)
    current = cell
    setText(value)
    place(cell) // after the text is in, so the tip's own size is known
  }

  const cellOf = (target: EventTarget | null): HTMLElement | null =>
    target instanceof Element ? target.closest<HTMLElement>(props.cellSelector) : null

  onMount(() => {
    const onMove = (event: MouseEvent): void => {
      if (pointerOnTip(event)) {
        return // the pointer moved onto the tip: keep it (1.4.13 hoverable)
      }
      const cell = cellOf(event.target)
      if (cell !== dismissed) {
        dismissed = null
      }
      if (cell !== null) {
        if ((cell !== current || !hovered) && cell !== dismissed) {
          show(cell, true)
        }
      } else if (current !== null && !current.contains(document.activeElement)) {
        hide()
      } else if (current !== null && hovered) {
        hovered = false
        place(current) // the pointer left the focused cell: uncover its focus ring
      }
    }
    const onFocusIn = (event: FocusEvent): void => {
      const cell = cellOf(event.target)
      if (cell === dismissed) {
        dismissed = null // the focus came back to the dismissed cell
      }
      if (cell !== null) {
        show(cell, false)
      } else {
        hide()
      }
    }
    const onPress = (): void => { byPointer = true }
    const onKey = (event: KeyboardEvent): void => {
      byPointer = false
      if (event.key === 'Escape' && current !== null) {
        dismissed = current
        hide()
      }
    }
    const onScroll = (): void => {
      if (current === null) {
        return
      }
      if (cellVisible(current)) {
        place(current)
      } else {
        hide()
      }
    }
    document.addEventListener('mousemove', onMove)
    document.addEventListener('focusin', onFocusIn)
    document.addEventListener('pointerdown', onPress, true)
    document.addEventListener('keydown', onKey, true)
    document.addEventListener('scroll', onScroll, true)
    onCleanup(() => {
      document.removeEventListener('mousemove', onMove)
      document.removeEventListener('focusin', onFocusIn)
      document.removeEventListener('pointerdown', onPress, true)
      document.removeEventListener('keydown', onKey, true)
      document.removeEventListener('scroll', onScroll, true)
    })
  })

  return (
    <Portal>
      <Show when={text() !== ''}>
        <div
          ref={(el) => { tip = el }}
          class="cell-full-tip"
          aria-hidden="true"
          style={{ left: `${position().left}px`, top: `${position().top}px`, width: width(), 'pointer-events': interactive() ? 'auto' : 'none' }}
        >
          {text()}
        </div>
      </Show>
    </Portal>
  )
}
