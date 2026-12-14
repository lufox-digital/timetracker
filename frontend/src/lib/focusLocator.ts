/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/**
 * A way back to a focused element that survives a re-render. A refetch renders
 * grid rows anew, so a stored element is detached afterwards; a grid cell is found
 * again by its row id and column key, and a control inside it by its position
 * among the cell's elements of the same tag. Outside a grid cell the element
 * itself is the only locator. Returns null when the element and its row are gone.
 */
export function focusLocator(el: HTMLElement): () => HTMLElement | null {
  const cell = el.closest<HTMLElement>('[data-row-id][data-col-key]')
  if (cell === null) {
    return () => (el.isConnected ? el : null)
  }
  const selector = `[data-row-id="${CSS.escape(cell.dataset.rowId ?? '')}"][data-col-key="${CSS.escape(cell.dataset.colKey ?? '')}"]`
  const tag = el.tagName.toLowerCase()
  const index = el === cell ? -1 : Array.from(cell.querySelectorAll(tag)).indexOf(el)

  return () => {
    if (el.isConnected) {
      return el
    }
    const again = document.querySelector<HTMLElement>(selector)
    if (again === null || index < 0) {
      return again
    }

    return again.querySelectorAll<HTMLElement>(tag)[index] ?? again
  }
}
