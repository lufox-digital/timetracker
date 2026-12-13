/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { cleanup, fireEvent, screen, waitFor, within } from '@solidjs/testing-library'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { expectBusyButtonKeepsFocus, never } from '../test/busyButton'

import type { EntityDescriptor } from '../admin/types'
import { renderWithProviders } from '../test/renderWithProviders'
import { AdminCrudShell } from './AdminCrudShell'

const getJson = vi.fn()
const postJson = vi.fn()

vi.mock('../api/client', () => ({
  SessionExpiredError: class extends Error {},
  ApiError: class extends Error {},
  apiErrorMessage: (_error: unknown, fallback: string) => fallback,
  getJson: (...args: unknown[]) => getJson(...args),
  postJson: (...args: unknown[]) => postJson(...args),
  postMultipart: vi.fn(),
}))

// A descriptor with its own validate: the shell renders its form with
// novalidate, so the browser's validation no longer stops a submit.
const descriptor: EntityDescriptor = {
  key: 'widgets',
  title: () => 'Widgets',
  listEndpoint: '/getWidgets',
  rowKey: 'widget',
  saveEndpoint: '/widget/save',
  deleteEndpoint: '/widget/delete',
  columns: [{ key: 'hours', label: () => 'Hours' }],
  fields: [
    { name: 'hours', label: () => 'Hours', type: 'number' },
    { name: 'day', label: () => 'Day', type: 'number', unit: 'hours' },
  ],
  rowLabel: () => 'widget',
  toForm: () => ({ id: 0, hours: 8, day: 8 }),
  toPayload: (values) => ({ ...values }),
  validate: () => ({}),
}

async function openAddDialog() {
  getJson.mockResolvedValue([])
  const utils = renderWithProviders(() => <AdminCrudShell descriptor={descriptor} options={() => []} />)
  await waitFor(() => expect(utils.getByRole('button', { name: 'Add' })).toBeInTheDocument())

  fireEvent.click(utils.getByRole('button', { name: 'Add' }))
  const dialog = await screen.findByRole('dialog')
  const form = dialog.querySelector('form') as HTMLFormElement
  expect(form.noValidate).toBe(true)

  return {
    ...utils,
    dialog,
    form,
    hours: within(dialog).getByRole('textbox', { name: 'Hours' }) as HTMLInputElement,
    day: within(dialog).getByRole('textbox', { name: 'Day' }) as HTMLInputElement,
  }
}

afterEach(() => {
  cleanup()
  getJson.mockReset()
  postJson.mockReset()
})

describe('AdminCrudShell number fields in a form with its own validate (#1075)', () => {
  it('saves a valid decimal', async () => {
    postJson.mockResolvedValue([1])
    const { form, hours, unmount } = await openAddDialog()

    fireEvent.input(hours, { target: { value: '7,5' } })
    form.requestSubmit()

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/widget/save', expect.objectContaining({ hours: 7.5 })))

    unmount()
  })

  it('refuses to save text that is not a number instead of saving the last valid number', async () => {
    const { dialog, form, hours, unmount } = await openAddDialog()

    fireEvent.input(hours, { target: { value: '7h' } })
    form.requestSubmit()

    expect(postJson).not.toHaveBeenCalled()
    expect(hours.getAttribute('aria-invalid')).toBe('true')
    expect(within(dialog).getByRole('alert')).toHaveTextContent('1 field needs attention.')
    expect(document.activeElement).toBe(hours)

    unmount()
  })

  it('counts an hours field that is not a duration too, though it has no decimal keypad', async () => {
    const { dialog, form, day, unmount } = await openAddDialog()
    // A full keyboard, so a phone can type "7:30".
    expect(day.getAttribute('inputmode')).toBeNull()

    fireEvent.input(day, { target: { value: '7:75' } })
    form.requestSubmit()

    expect(postJson).not.toHaveBeenCalled()
    expect(day.getAttribute('aria-invalid')).toBe('true')
    expect(within(dialog).getByRole('alert')).toHaveTextContent('1 field needs attention.')
    expect(document.activeElement).toBe(day)

    unmount()
  })

  it('saves a duration typed into an hours field as decimal hours', async () => {
    postJson.mockResolvedValue([1])
    const { form, day, unmount } = await openAddDialog()

    fireEvent.input(day, { target: { value: '7:30' } })
    form.requestSubmit()

    await waitFor(() => expect(postJson).toHaveBeenCalledWith('/widget/save', expect.objectContaining({ day: 7.5 })))

    unmount()
  })
})

describe('AdminCrudShell while saving', () => {
  it('keeps the save button focusable and ignores a second submit', async () => {
    postJson.mockReturnValue(never())
    const { dialog, form, unmount } = await openAddDialog()
    const save = within(dialog).getByRole('button', { name: 'Save' })
    form.requestSubmit()

    await waitFor(() => expectBusyButtonKeepsFocus(save))
    form.requestSubmit()
    expect(postJson).toHaveBeenCalledTimes(1)

    unmount()
  })
})
