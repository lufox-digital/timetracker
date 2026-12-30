/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { useQuery } from '@tanstack/solid-query'
import { createMemo, createSignal, For, Show } from 'solid-js'

import { apiErrorMessage, getFile, SessionExpiredError } from '../api/client'
import { customersQuery, projectsQuery, usersQuery } from '../api/queries'
import { OptionSelect } from '../components/OptionSelect'
import { appConfig } from '../config'
import { downloadBlob } from '../lib/downloadBlob'
import { m } from '../paraglide/messages.js'

const MONTH_VALUES = Array.from({ length: 12 }, (_, i) => i + 1)

/** Builds the same-origin export URL. */
function exportHref(params: Record<string, string | number>): string {
  const query = new URLSearchParams()
  for (const [key, value] of Object.entries(params)) {
    query.set(key, String(value))
  }

  return `/controlling/export?${query.toString()}`
}

export default function Billing() {
  const config = appConfig()
  const now = new Date()
  // Default to the previous month; in January that is December of last year.
  const isJanuary = now.getMonth() === 0
  const defaultYear = isJanuary ? now.getFullYear() - 1 : now.getFullYear()
  const defaultMonth = isJanuary ? 12 : now.getMonth() // previous month, 1-based

  const [user, setUser] = createSignal(0)
  const [project, setProject] = createSignal(0)
  const [customer, setCustomer] = createSignal(0)
  const [year, setYear] = createSignal(defaultYear)
  const [month, setMonth] = createSignal(defaultMonth)
  const [billable, setBillable] = createSignal(false)
  const [ticketTitles, setTicketTitles] = createSignal(false)
  const [exporting, setExporting] = createSignal(false)
  const [error, setError] = createSignal('')
  const [ticketsWithoutTitle, setTicketsWithoutTitle] = createSignal(0)

  const users = useQuery(usersQuery)
  const projects = useQuery(projectsQuery)
  const customers = useQuery(customersQuery)

  const years = Array.from({ length: 5 }, (_, i) => now.getFullYear() - i)

  // 0 is "all" for the server, for the year as for the month.
  const chooseYear = (value: number): void => {
    setYear(value)
    // The server ignores a month next to all years; the page shows what it exports.
    if (value === 0) setMonth(0)
  }

  // Use the 15th so a timezone offset can't shift the label to another month.
  const monthOptions = createMemo(() => {
    const formatter = new Intl.DateTimeFormat(config.locale, { month: 'long' })

    return MONTH_VALUES.map((value) => ({ value, label: formatter.format(new Date(2000, value - 1, 15)) }))
  })

  const href = createMemo(() =>
    exportHref({
      userid: user(),
      year: year(),
      month: month(),
      project: project(),
      customer: customer(),
      billable: billable() ? 1 : 0,
      tickettitles: ticketTitles() ? 1 : 0,
    }),
  )

  // The selects are disabled until their reference data resolves; block the
  // export the same way so it can't fire against a half-loaded form.
  const referencesPending = () => users.isPending || projects.isPending || customers.isPending
  const exportBlocked = () => referencesPending() || exporting()

  // Fetched and handed to the browser as a download: behind a plain download link
  // the reason of a refusal (Jira cannot be read, not authorized) stays unseen.
  async function downloadExport(): Promise<void> {
    setError('')
    setTicketsWithoutTitle(0)
    setExporting(true)
    try {
      const { blob, filename, headers } = await getFile(href(), m.billing_export_failed())
      downloadBlob(blob, filename)
      setTicketsWithoutTitle(Number(headers.get('X-Tickets-Without-Title') ?? 0))
    } catch (caught) {
      if (!(caught instanceof SessionExpiredError)) {
        setError(apiErrorMessage(caught, m.billing_export_failed()))
      }
    } finally {
      setExporting(false)
    }
  }

  return (
    <section class="form-page">
      <Show when={users.isError || projects.isError || customers.isError}>
        <p role="alert">{m.app_load_error()}</p>
      </Show>
      <form class="stack-form" onSubmit={(event) => event.preventDefault()}>
        <OptionSelect
          label={m.billing_user()}
          value={user()}
          onInput={setUser}
          options={users.data}
          allLabel={m.billing_all()}
          disabled={users.isPending}
        />
        <OptionSelect
          label={m.billing_project()}
          value={project()}
          onInput={setProject}
          options={projects.data}
          allLabel={m.billing_all()}
          disabled={projects.isPending}
        />
        <OptionSelect
          label={m.billing_customer()}
          value={customer()}
          onInput={setCustomer}
          options={customers.data}
          allLabel={m.billing_all()}
          disabled={customers.isPending}
        />

        <label class="field">
          <span>{m.billing_year()}</span>
          <select value={year()} onInput={(event) => chooseYear(Number(event.currentTarget.value))}>
            <option value={0}>{m.billing_all_years()}</option>
            <For each={years}>
              {(value) => <option value={value}>{value}</option>}
            </For>
          </select>
        </label>

        <label class="field">
          <span>{m.billing_month()}</span>
          <select value={month()} disabled={year() === 0} onInput={(event) => setMonth(Number(event.currentTarget.value))}>
            <option value={0}>{m.billing_all_months()}</option>
            <For each={monthOptions()}>
              {(option) => <option value={option.value}>{option.label}</option>}
            </For>
          </select>
        </label>

        {/* The server refuses the filter on an instance that does not read the label. */}
        <Show when={config.billableExportEnabled}>
          <label class="field-check">
            <input type="checkbox" checked={billable()} onInput={(e) => setBillable(e.currentTarget.checked)} />
            <span>{m.billing_billable_only()}</span>
          </label>
        </Show>
        <label class="field-check">
          <input type="checkbox" checked={ticketTitles()} onInput={(e) => setTicketTitles(e.currentTarget.checked)} />
          <span>{m.billing_ticket_titles()}</span>
        </label>

        <div class="form-actions">
          {/* A link, so its address can be copied for a script or opened in a new tab. */}
          <a
            class="primary-button"
            classList={{ 'is-disabled': exportBlocked() }}
            href={href()}
            download=""
            aria-disabled={exportBlocked() ? 'true' : undefined}
            onClick={(event) => {
              if (exportBlocked()) {
                event.preventDefault()

                return
              }
              // A modified click (new tab or window, middle button) stays the
              // browser's: it requests the export itself, as a plain link would.
              if (event.ctrlKey || event.metaKey || event.shiftKey || event.button !== 0) {
                return
              }
              event.preventDefault()
              void downloadExport()
            }}
          >
            {exporting() ? m.billing_exporting() : m.billing_export()}
          </a>
          <Show when={error()}>
            <p class="form-status is-error" role="alert">{error()}</p>
          </Show>
          {/* Always in the page: a screen reader announces a change of a status it knows. */}
          <p class="form-status is-warning" role="status">
            <Show when={ticketsWithoutTitle() > 0}>{m.billing_tickets_without_title({ count: ticketsWithoutTitle() })}</Show>
          </p>
        </div>
      </form>
    </section>
  )
}
