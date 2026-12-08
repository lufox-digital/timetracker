/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { cleanup, fireEvent, render, screen } from '@solidjs/testing-library'
import { afterEach, describe, expect, it } from 'vitest'

import { AppearanceSection } from './AppearanceSection'

/** The section's select that offers the option `value` — found without its name,
 *  so a wrong name shows up in the assertion's diff rather than as "not found". */
function selectOffering(value: string): HTMLSelectElement {
  return screen.getAllByRole('combobox').find((select) =>
    Array.from((select as HTMLSelectElement).options).some((option) => option.value === value),
  ) as HTMLSelectElement
}

afterEach(() => {
  cleanup()
  localStorage.clear()
  document.documentElement.removeAttribute('data-font')
  document.documentElement.style.removeProperty('--font-scale')
})

describe('AppearanceSection', () => {
  it('applies the body-font preference to <html> on change', () => {
    const { container } = render(() => <AppearanceSection />)

    const fontSelect = Array.from(container.querySelectorAll('select')).find((select) =>
      Array.from(select.options).some((option) => option.value === 'dyslexic'),
    ) as HTMLSelectElement
    fireEvent.change(fontSelect, { target: { value: 'dyslexic' } })

    expect(document.documentElement.getAttribute('data-font')).toBe('dyslexic')
    expect(localStorage.getItem('timetracker-font')).toBe('dyslexic')
  })

  it('keeps the instantly-applied device preferences outside any form', () => {
    const { getByRole, getByText } = render(() => <AppearanceSection />)

    const device = getByRole('group', { name: 'Appearance' })
    // The h2 lives inside the legend: the same node names the group and enters
    // the page outline, so the title is announced once, not twice.
    expect(getByRole('heading', { level: 2, name: 'Appearance' })).toBeInTheDocument()
    // The section states its save semantics right under the title.
    expect(getByText(/apply immediately — no Save needed/)).toBeInTheDocument()

    // Device-local preferences are deliberately not part of any form — they
    // persist to localStorage on change, nothing here is submitted.
    expect(device.closest('form')).toBeNull()
    expect(device.querySelector('button[type="submit"]')).toBeNull()
    // All five live here: Enter behavior, date format, font, text size, layout.
    expect(device.querySelectorAll('select')).toHaveLength(5)
  })

  // A hint inside a wrapping <label> would join the select's name; each select
  // is named by its label alone and described by its hint (#1091).
  it.each([
    ['down', 'Enter while editing', 'In a table cell. Tab always moves to the next cell.'],
    ['dyslexic', 'Font', 'Body text only; headings stay unchanged.'],
    ['side', 'Navigation layout', 'Choose where the menu sits.'],
  ])('names the select offering %s "%s" and describes it with its hint', (value, name, hint) => {
    render(() => <AppearanceSection />)

    const select = selectOffering(value)
    expect(select).toHaveAccessibleName(name)
    expect(select).toHaveAccessibleDescription(hint)
  })

  it('names the text-size select by its label alone', () => {
    render(() => <AppearanceSection />)

    expect(selectOffering('larger')).toHaveAccessibleName('Text size')
  })

  it('names the date-format controls by their labels and describes them with the pattern hint and the preview', () => {
    render(() => <AppearanceSection />)

    const select = selectOffering('custom')
    expect(select).toHaveAccessibleName('Date format')
    expect(select).toHaveAccessibleDescription(/^Preview: \S+$/)

    fireEvent.change(select, { target: { value: 'custom' } })

    expect(select).toHaveAccessibleName('Date format')
    expect(select).toHaveAccessibleDescription(/^Preview: \S+$/)
    const pattern = screen.getByRole('textbox')
    expect(pattern).toHaveAccessibleName('Custom date pattern')
    expect(pattern).toHaveAccessibleDescription(/^Tokens: YYYY YY MM M DD D .* editing always uses ISO\. Preview: \S+$/)
  })
})
