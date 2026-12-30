/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import type { Component } from 'solid-js'
import { fireEvent, waitFor } from '@solidjs/testing-library'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { axe } from 'vitest-axe'

import { renderWithProviders } from '../test/renderWithProviders'
import Billing from './Billing'

const getJson = vi.fn()
const getFile = vi.fn()
const downloadBlob = vi.fn()

vi.mock('../api/client', async (importOriginal) => ({
  ...(await importOriginal<typeof import('../api/client')>()),
  getJson: (...args: unknown[]) => getJson(...args),
  getFile: (...args: unknown[]) => getFile(...args),
}))
vi.mock('../lib/downloadBlob', () => ({ downloadBlob: (...args: unknown[]) => downloadBlob(...args) }))

const { ApiError, SessionExpiredError } = await import('../api/client')

async function renderBilling() {
  const page = renderWithProviders(undefined, { route: { initialPath: '/billing', component: Billing as Component } })
  const link = () => page.getByRole('link', { name: /Export/ }) as HTMLAnchorElement
  await waitFor(() => expect(link()).not.toHaveAttribute('aria-disabled'))

  return { ...page, link }
}

describe('Billing', () => {
  const config = window.APP_CONFIG!

  beforeEach(() => {
    getJson.mockResolvedValue([])
  })

  afterEach(() => {
    config.billableExportEnabled = true
    getJson.mockReset()
    getFile.mockReset()
    downloadBlob.mockReset()
  })

  it('offers the billable filter where the instance reads the label', async () => {
    const { getByRole, link, unmount } = await renderBilling()

    fireEvent.click(getByRole('checkbox', { name: 'Limit export to billable entries' }))
    expect(new URL(link().href).searchParams.get('billable')).toBe('1')

    unmount()
  })

  it('hides the billable filter where the server would refuse it', async () => {
    config.billableExportEnabled = false
    const { queryByRole, getByRole, link, unmount } = await renderBilling()

    expect(queryByRole('checkbox', { name: 'Limit export to billable entries' })).toBeNull()
    expect(getByRole('checkbox', { name: 'Insert ticket titles' })).toBeInTheDocument()
    expect(new URL(link().href).searchParams.get('billable')).toBe('0')

    unmount()
  })

  it('saves the file under the name the server gives it', async () => {
    const blob = new Blob(['xlsx'])
    getFile.mockResolvedValue({ blob, filename: '2026_11_developer.xlsx' })
    const { link, unmount } = await renderBilling()

    // fireEvent returns false when the handler cancelled the browser's default.
    expect(fireEvent.click(link())).toBe(false)
    await waitFor(() => expect(downloadBlob).toHaveBeenCalledWith(blob, '2026_11_developer.xlsx'))
    expect(getFile).toHaveBeenCalledWith(link().getAttribute('href'), 'The export failed.')

    unmount()
  })

  it('shows why the server refused, and clears it with the next export', async () => {
    getFile.mockRejectedValueOnce(new ApiError(502, 'Jira: Could not read the billable label'))
    getFile.mockReturnValueOnce(new Promise(() => undefined))
    const { container, link, getByRole, queryByRole, unmount } = await renderBilling()

    fireEvent.click(link())
    await waitFor(() => expect(getByRole('alert')).toHaveTextContent('Jira: Could not read the billable label'))
    expect(downloadBlob).not.toHaveBeenCalled()
    expect(await axe(container)).toHaveNoViolations()

    fireEvent.click(link())
    await waitFor(() => expect(queryByRole('alert')).toBeNull())

    unmount()
  })

  it('sends no second request while an export runs', async () => {
    getFile.mockReturnValue(new Promise(() => undefined))
    const { link, unmount } = await renderBilling()

    fireEvent.click(link())
    await waitFor(() => expect(link()).toHaveAttribute('aria-disabled', 'true'))
    expect(link()).toHaveTextContent('Exporting…')
    fireEvent.click(link())
    expect(getFile).toHaveBeenCalledTimes(1)

    unmount()
  })

  it('leaves an expired session to the re-login overlay', async () => {
    getFile.mockRejectedValue(new SessionExpiredError())
    const { link, queryByRole, unmount } = await renderBilling()

    fireEvent.click(link())
    await waitFor(() => expect(getFile).toHaveBeenCalledTimes(1))
    await waitFor(() => expect(link()).not.toHaveAttribute('aria-disabled'))
    expect(queryByRole('alert')).toBeNull()

    unmount()
  })

  it('leaves a modified click to the browser', async () => {
    const { link, unmount } = await renderBilling()

    for (const modified of [{ ctrlKey: true }, { metaKey: true }, { shiftKey: true }, { button: 1 }]) {
      expect(fireEvent.click(link(), modified)).toBe(true)
    }
    expect(getFile).not.toHaveBeenCalled()

    unmount()
  })
})
