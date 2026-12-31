/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import type { Component } from 'solid-js'
import { fireEvent, waitFor } from '@solidjs/testing-library'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { axe } from 'vitest-axe'

import { m } from '../paraglide/messages.js'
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
    vi.useRealTimers()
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

  it.each([
    ['2026-07-15T12:00:00', '2026', '6'],
    ['2027-01-15T12:00:00', '2026', '12'],
  ])('offers all years and all months, and starts with the previous month (on %s)', async (now, previousYear, previousMonth) => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(new Date(now))
    const { getByRole, link, unmount } = await renderBilling()
    const year = getByRole('combobox', { name: 'Year' }) as HTMLSelectElement
    const month = getByRole('combobox', { name: 'Month' }) as HTMLSelectElement

    expect(year.options[0]).toHaveTextContent('All years')
    expect(month.options[0]).toHaveTextContent('All months')
    expect([year.value, month.value]).toEqual([previousYear, previousMonth])
    expect(new URL(link().href).searchParams.get('year')).toBe(previousYear)
    expect(new URL(link().href).searchParams.get('month')).toBe(previousMonth)

    fireEvent.input(month, { target: { value: '0' } })
    expect(new URL(link().href).searchParams.get('month')).toBe('0')
    expect(new URL(link().href).searchParams.get('year')).toBe(previousYear)

    unmount()
  })

  it('exports whole years once all years are chosen', async () => {
    const { getByRole, link, unmount } = await renderBilling()
    const year = getByRole('combobox', { name: 'Year' }) as HTMLSelectElement
    const month = getByRole('combobox', { name: 'Month' }) as HTMLSelectElement
    const thisYear = year.value

    fireEvent.input(year, { target: { value: '0' } })
    expect(new URL(link().href).searchParams.get('year')).toBe('0')
    expect(new URL(link().href).searchParams.get('month')).toBe('0')
    expect(month.value).toBe('0')
    expect(month).toBeDisabled()

    fireEvent.input(year, { target: { value: thisYear } })
    expect(month).not.toBeDisabled()

    unmount()
  })

  it('saves the file under the name the server gives it', async () => {
    const blob = new Blob(['xlsx'])
    getFile.mockResolvedValue({ blob, filename: '2026_11_developer.xlsx', headers: new Headers() })
    const { link, queryByText, unmount } = await renderBilling()

    // fireEvent returns false when the handler cancelled the browser's default.
    expect(fireEvent.click(link())).toBe(false)
    await waitFor(() => expect(downloadBlob).toHaveBeenCalledWith(blob, '2026_11_developer.xlsx'))
    expect(getFile).toHaveBeenCalledWith(link().getAttribute('href'), 'The export failed.')
    await waitFor(() => expect(link()).not.toHaveAttribute('aria-disabled'))
    expect(queryByText(/Jira could not be queried/)).toBeNull()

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

  it('says how many tickets have no title, and clears it with the next export', async () => {
    getFile.mockResolvedValueOnce({ blob: new Blob(['xlsx']), filename: 'x.xlsx', headers: new Headers({ 'X-Tickets-Without-Title': '3000' }) })
    getFile.mockReturnValueOnce(new Promise(() => undefined))
    const { container, link, findByText, queryByText, unmount } = await renderBilling()

    fireEvent.click(link())
    const notice = await findByText('Jira could not be queried completely: 3000 tickets have no title in this file. Try again later, or limit the export to one user, project or customer.')
    expect(notice).toHaveAttribute('role', 'status')
    expect(downloadBlob).toHaveBeenCalledTimes(1)
    expect(await axe(container)).toHaveNoViolations()

    fireEvent.click(link())
    await waitFor(() => expect(queryByText(/Jira could not be queried/)).toBeNull())

    unmount()
  })

  it.each([
    ['en', 1, 'Jira could not be queried completely: 1 ticket has no title in this file. Try again later, or limit the export to one user, project or customer.'],
    ['de', 2, 'Jira konnte nicht vollständig abgefragt werden: 2 Tickets haben in dieser Datei keinen Titel. Versuchen Sie es später erneut oder schränken Sie den Export auf einen Mitarbeiter, ein Projekt oder einen Kunden ein.'],
    ['es', 2, 'No se pudo consultar Jira por completo: 2 tickets no tienen título en este archivo. Inténtelo de nuevo más tarde o limite la exportación a un usuario, un proyecto o un cliente.'],
    ['fr', 2, "Jira n'a pas pu être interrogé entièrement : 2 tickets n'ont pas de titre dans ce fichier. Réessayez plus tard ou limitez l'export à un utilisateur, un projet ou un client."],
    ['ru', 21, 'Не удалось получить все данные из Jira: у 21 тикета в этом файле нет названия. Повторите попытку позже или ограничьте экспорт одним пользователем, проектом или клиентом.'],
    ['ru', 5, 'Не удалось получить все данные из Jira: у 5 тикетов в этом файле нет названия. Повторите попытку позже или ограничьте экспорт одним пользователем, проектом или клиентом.'],
  ] as const)('has the notice in %s for %d tickets', (locale, count, text) => {
    expect(m.billing_tickets_without_title({ count }, { locale })).toBe(text)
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
