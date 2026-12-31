/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { useQueryClient, useQuery } from '@tanstack/solid-query'
import { createComputed, createMemo, createSignal, createUniqueId, For, Match, onCleanup, Show, Switch } from 'solid-js'
import { createStore, reconcile } from 'solid-js/store'
import { Dynamic } from 'solid-js/web'

import { ApiError, apiErrorMessage, getJson, postJson, postMultipart } from '../api/client'
import { coerceActive, optionSourceKey } from '../api/queries'
import { chipValues, createInlineGridEdit, fieldSelectOptions, InlineEditor, INLINE_OVERLAY_TYPES, INLINE_TYPES, numberEcho, numberInvalidMessage, numberPlaceholder, ReadonlyChips } from '../lib/inlineGridEdit'
import { ChipSelect } from '../lib/chipSelect'
import { gridNav } from '../lib/gridNavigation'
import { DiskIcon, DownloadIcon, EditIcon, RefreshIcon, ResetIcon, TrashIcon } from '../lib/icons'
import { getFitColumns, setFitColumns } from '../lib/adminColumnFit'
import { createAdminTableLayout } from '../lib/adminTableLayout'
import { formatNumberInput, parseNumberField } from '../lib/decimal'
import { downloadBlob } from '../lib/downloadBlob'
import { syncOneByOne, type FailedProject, type UntriedProject } from '../lib/subticketRun'
import { AdminFitControl } from './AdminFitControl'
import { CellOverflowTip } from './CellOverflowTip'
import { DateField } from './DateField'
import { PageDialog } from './PageDialog'
import { RelationsPopover } from './RelationsPopover'
import { SyncFailureReason } from './SyncFailureReason'
import { m } from '../paraglide/messages.js'
import { clearPendingAdd, pendingAdd } from '../admin/pendingAdd'
import type { ColumnDef, EntityDescriptor, FieldDef, FormValues, OptionLookup } from '../admin/types'

type Row = Record<string, unknown>


// Rows rendered per page. The list is fetched whole (a few hundred KB even for
// ~1k rows) but rendering every row at once is the cost — paging keeps the DOM,
// the gridNav ARIA sync and per-row work bounded.
const PAGE_SIZE = 50

// Compares two sort values number by number; NaN counts as the lowest.
function compareNumbers(a: number | readonly number[], b: number | readonly number[]): number {
  const left = typeof a === 'number' ? [a] : a
  const right = typeof b === 'number' ? [b] : b
  for (let i = 0; i < Math.max(left.length, right.length); i++) {
    const x = left[i] ?? -Infinity
    const y = right[i] ?? -Infinity
    const l = Number.isNaN(x) ? -Infinity : x
    const r = Number.isNaN(y) ? -Infinity : y
    if (l !== r) {
      return l < r ? -1 : 1
    }
  }

  return 0
}

// One CSV field: guard against formula injection (a leading =,+,-,@ is neutered
// with a leading apostrophe) and quote/escape per RFC 4180.
function csvCell(value: string): string {
  // Trim before the formula check: Excel strips leading whitespace and would
  // still run "   =cmd", so a non-trimmed test could be bypassed.
  const safe = /^[=+\-@]/.test(value.trim()) ? `'${value}` : value

  return /[",\r\n]/.test(safe) ? `"${safe.replaceAll('"', '""')}"` : safe
}


interface SyncFailure {
  reason: string
  projects: string[]
}

// One line for each reason: a project lead without a Jira connection usually
// stops several projects at once. A project name is unique only within a customer.
function groupByReason(failed: readonly FailedProject[]): SyncFailure[] {
  const byReason = new Map<string, string[]>()
  for (const { project, customer, reason } of failed) {
    byReason.set(reason, [...(byReason.get(reason) ?? []), `${project} (${customer})`])
  }

  return [...byReason].map(([reason, projects]) => ({ reason, projects }))
}

/** On/off indicator for a boolean column: a green dot for true, empty for false,
 *  with visually-hidden Yes/No so it isn't colour-only (WCAG 1.4.1). */
function BoolDot(props: Readonly<{ on: boolean }>) {
  return (
    <span class="bool-cell">
      <Show when={props.on}><span class="bool-dot" aria-hidden="true" /></Show>
      <span class="visually-hidden">{props.on ? m.app_yes() : m.app_no()}</span>
    </span>
  )
}

/**
 * Reusable admin CRUD surface: a list grid + add/edit modal form + delete,
 * driven entirely by an EntityDescriptor. The list responses are row-wrapped
 * ({user:{…}} etc.); save/delete go out as typed JSON (#[MapRequestPayload]).
 */
export function AdminCrudShell(props: {
  descriptor: EntityDescriptor
  options: OptionLookup
}) {
  const queryClient = useQueryClient()
  const listKey = () => ['admin-list', props.descriptor.key] as const

  const list = useQuery(() => ({
    queryKey: listKey(),
    queryFn: () => getJson<Row[]>(props.descriptor.listEndpoint),
  }))

  // A save/delete changes both this grid's rows and the shared option source
  // that other entities resolve relation labels from and that every edit-form
  // dropdown reads. The grid and the option source are separate caches of the
  // same endpoint (['admin-list', key] vs ['all-<key>']), so invalidate both —
  // otherwise cross-entity columns and dropdowns keep showing stale labels.
  async function refreshAfterMutation() {
    await Promise.all([
      queryClient.invalidateQueries({ queryKey: listKey() }),
      queryClient.invalidateQueries({ queryKey: optionSourceKey(props.descriptor.key) }),
    ])
  }

  // Put a saved row into the cached list in place of the row under oldId, in the
  // list's row-wrapped shape. The reconciling refetch replaces it again.
  function replaceListedRow(oldId: number, saved: Row): void {
    const { rowKey } = props.descriptor
    queryClient.setQueryData<Row[]>(listKey(), (existing) => existing?.map((wrapped) => {
      const listed = wrapped?.[rowKey] as Row | null | undefined

      return listed != null && Number(listed.id) === oldId ? { ...wrapped, [rowKey]: saved } : wrapped
    }))
  }

  // Optimistic locking (#1134): a save names the version of the record its edit
  // started from, and the server refuses it with a 409 once another save or a
  // user's own locale change moved the record on. The listed row holds the
  // version as the list was fetched; a save of this page answers the version it
  // stored, which the next save of the same edit names even before the refetch
  // lands (versions only grow, so the larger of the two is the newer).
  const answeredVersions = new Map<number, number>()
  function versionOf(row: Row | null): number | undefined {
    if (row === null) {
      return undefined
    }
    const listed = typeof row.version === 'number' ? row.version : undefined
    const answered = answeredVersions.get(Number(row.id))

    return listed === undefined || answered === undefined ? (listed ?? answered) : Math.max(listed, answered)
  }
  function withVersion(payload: Record<string, unknown>, version: number | undefined): Record<string, unknown> {
    return version === undefined ? payload : { ...payload, version }
  }
  // Save answers are row-shaped ({ id, ... }) or positional ([id, ...] plus a
  // version key); either way they name the id they stored.
  function noteAnsweredVersion(saved: unknown): void {
    const answer = (saved ?? {}) as { id?: unknown; 0?: unknown; version?: unknown }
    const id = answer.id ?? answer[0]
    if (typeof id === 'number' && typeof answer.version === 'number') {
      answeredVersions.set(id, answer.version)
    }
  }
  // A refused save leaves the record as the other writer stored it; the list is
  // fetched again so a reset of the row, or a reopened form, starts from there.
  // The answer this page noted for the record is forgotten then, and when the
  // record is deleted.
  function forgetOnConflict(caught: unknown, id: number): boolean {
    if (!(caught instanceof ApiError && caught.status === 409)) {
      return false
    }
    answeredVersions.delete(id)

    return true
  }
  // A delete refused because the record changed (409) or is gone (404) since
  // the list was loaded (#1159): the list is fetched again to show it as stored.
  function forgetOnStaleDelete(caught: unknown, id: number): boolean {
    if (!(caught instanceof ApiError && (caught.status === 409 || caught.status === 404))) {
      return false
    }
    answeredVersions.delete(id)

    return true
  }
  async function refreshOnConflict(caught: unknown, id: number): Promise<void> {
    if (forgetOnConflict(caught, id)) {
      await refreshAfterMutation()
    }
  }

  const [editing, setEditing] = createSignal<FormValues | null>(null)
  // The record the open form was opened from, and its version (#1134).
  let editingRowId = 0
  let editingVersion: number | undefined
  // The dialog saves from the version it opened from. A save of the same row this
  // page started before (the inline edit the dialog took over) may answer only
  // after the dialog opened: that answer is the dialog's base too. A newer listed
  // version is not: it is another writer's, and the save must be refused.
  function formVersion(): number | undefined {
    const answered = answeredVersions.get(editingRowId)

    return editingVersion === undefined || answered === undefined ? editingVersion : Math.max(editingVersion, answered)
  }
  // A store (not a signal) so typing in one field updates only that field's
  // control instead of recreating the whole object and re-evaluating every
  // FieldControl on each keystroke.
  const [values, setValues] = createStore<FormValues>({})
  const [error, setError] = createSignal('')
  // Client-side field errors from descriptor.validate (field name → message).
  const [fieldErrors, setFieldErrors] = createSignal<Record<string, string>>({})
  let formEl: HTMLFormElement | undefined
  const [saving, setSaving] = createSignal(false)
  // Transient success confirmation (save/delete) shown in the toolbar.
  const [notice, setNotice] = createSignal('')
  let noticeTimer: ReturnType<typeof setTimeout> | undefined
  function flashNotice(message: string) {
    setNotice(message)
    clearTimeout(noticeTimer)
    noticeTimer = setTimeout(() => setNotice(''), 3000)
  }
  onCleanup(() => clearTimeout(noticeTimer))

  // List payloads are row-wrapped ({customer:{…}}, {user:{…}}, …). Unwrap by the
  // descriptor's rowKey and drop any row whose wrapper is missing or null —
  // handing the grid an undefined row would crash it (reading a column value
  // off undefined).
  const rows = createMemo<Row[]>(() =>
    (list.data ?? [])
      .map((row) => row?.[props.descriptor.rowKey])
      .filter((row): row is Row => row != null && typeof row === 'object'),
  )

  // Column sorting, in the order of the visible values: a column with a
  // sortValue compares those numbers (a factor: 1.125 before 1.5; contract hours
  // day by day), every other column its cellText() (id→label, ✓/—, …) with
  // numeric collation. Clicking a header cycles none → ascending → descending → none.
  const [sort, setSort] = createSignal<{ key: string; dir: 'asc' | 'desc' } | null>(null)
  // Free-text filter: matches against the visible text of every column.
  const [filter, setFilter] = createSignal('')
  // Entities with an `active` flag default to hiding inactive records.
  const hasActiveField = (): boolean => props.descriptor.fields.some((field) => field.name === 'active')
  const [hideInactive, setHideInactive] = createSignal(true)
  const [page, setPage] = createSignal(0)

  // Bulk-import dialog (only rendered when the descriptor declares importAction).
  const [importing, setImporting] = createSignal(false)
  const [importUrl, setImportUrl] = createSignal('')
  const [importFile, setImportFile] = createSignal<File | null>(null)
  const [importBusy, setImportBusy] = createSignal(false)
  const [importError, setImportError] = createSignal('')
  let fileInputEl: HTMLInputElement | undefined

  function resetImport(): void {
    setImportUrl('')
    setImportFile(null)
    // Clear the native input too — the reactive signal doesn't reach the DOM's
    // shown filename.
    if (fileInputEl) {
      fileInputEl.value = ''
    }
  }

  async function runImport(event: SubmitEvent): Promise<void> {
    event.preventDefault()
    if (importBusy()) {
      return
    }
    const action = props.descriptor.importAction
    if (!action) {
      return
    }

    const form = new FormData()
    const file = importFile()
    if (file) {
      form.set('file', file)
    } else if (importUrl().trim() !== '') {
      form.set('url', importUrl().trim())
    } else {
      setImportError(action.needsInput())

      return
    }

    setImportBusy(true)
    setImportError('')
    try {
      const body = await postMultipart(action.endpoint, form)
      const result = JSON.parse(body) as { imported?: number; updated?: number }
      await queryClient.invalidateQueries({ queryKey: listKey() })
      setImporting(false)
      resetImport()
      setNotice(action.done({ imported: result.imported ?? 0, updated: result.updated ?? 0 }))
    } catch (error) {
      setImportError(apiErrorMessage(error, action.error()))
    } finally {
      setImportBusy(false)
    }
  }

  const cellText = (row: Row, col: ColumnDef): string =>
    col.render ? col.render(row, props.options) : String(row[col.key] ?? '')
  // The text on screen; the CSV export keeps cellText() (dot decimals).
  const shownText = (row: Row, col: ColumnDef): string =>
    col.display ? col.display(row, props.options) : cellText(row, col)

  function toggleSort(key: string) {
    setSort((current) =>
      current?.key !== key ? { key, dir: 'asc' } : current.dir === 'asc' ? { key, dir: 'desc' } : null,
    )
  }

  const ariaSort = (key: string): 'ascending' | 'descending' | 'none' => {
    const current = sort()

    return current?.key === key ? (current.dir === 'asc' ? 'ascending' : 'descending') : 'none'
  }

  // Active column shows its direction; the rest show a dim neutral cue so
  // sortability is discoverable at rest (incl. on touch, where there's no hover).
  const sortGlyph = (key: string): string => {
    const current = sort()

    return current?.key === key ? (current.dir === 'asc' ? '▲' : '▼') : '⇅'
  }

  // Decorate each row with its full-text haystack ONCE per data/columns/options
  // change — not per keystroke. Filtering then only runs `.includes` on these
  // precomputed strings, so typing in the filter box stays cheap on big lists.
  const decorated = createMemo(() => {
    const columns = props.descriptor.columns

    return rows().map((row) => ({
      row,
      haystack: columns.map((col) => shownText(row, col)).join(' ').toLowerCase(),
    }))
  })

  const visibleRows = createMemo<Row[]>(() => {
    const current = sort()
    const query = filter().trim().toLowerCase()
    let matched = query === '' ? decorated() : decorated().filter((entry) => entry.haystack.includes(query))
    if (hasActiveField() && hideInactive()) {
      matched = matched.filter((entry) => Boolean(entry.row.active))
    }
    const sortCol = current && props.descriptor.columns.find((c) => c.key === current.key)
    if (!current || !sortCol) {
      return matched.map((entry) => entry.row)
    }
    const factor = current.dir === 'asc' ? 1 : -1

    return matched
      .map((entry) => ({ row: entry.row, text: cellText(entry.row, sortCol), numbers: sortCol.sortValue?.(entry.row) }))
      .sort((a, b) =>
        factor *
        (a.numbers !== undefined && b.numbers !== undefined
          ? compareNumbers(a.numbers, b.numbers)
          : a.text.localeCompare(b.text, undefined, { numeric: true })),
      )
      .map((entry) => entry.row)
  })

  // Client-side paging over the filtered/sorted rows. Reset to the first page
  // whenever the result set changes (filter / sort / active toggle); the slice
  // start is clamped so a shrunk result set can't strand us past the last page.
  const pageCount = createMemo(() => Math.max(1, Math.ceil(visibleRows().length / PAGE_SIZE)))
  // Reset to the first page whenever the result set changes (visibleRows already
  // tracks filter/sort/active toggle + data refetches). createComputed runs in
  // the reactive phase before render, so there's no flash of the old page.
  createComputed(() => {
    visibleRows()
    setPage(0)
  })
  const pagedRows = createMemo<Row[]>(() => {
    const start = Math.min(page(), pageCount() - 1) * PAGE_SIZE

    return visibleRows().slice(start, start + PAGE_SIZE)
  })

  // Export the given rows as the column values shown (all-filtered, or selected).
  function exportCsv(rowsToExport: Row[]) {
    const columns = props.descriptor.columns
    const lines = [columns.map((col) => csvCell(col.label()))]
    for (const row of rowsToExport) {
      lines.push(columns.map((col) => csvCell(cellText(row, col))))
    }
    const csv = lines.map((cells) => cells.join(',')).join('\r\n')
    // Prepend a BOM (explicit escape, not a literal char) so Excel reads UTF-8.
    const blob = new Blob(['\uFEFF', csv], { type: 'text/csv;charset=utf-8;' })
    downloadBlob(blob, `${props.descriptor.key}.csv`)
  }

  // ---- Row selection + bulk actions ---------------------------------------
  // Selection is keyed by stable row id and persists across pages/filtering.
  const [selected, setSelected] = createStore<Record<number, boolean>>({})
  const selectedRows = createMemo<Row[]>(() => visibleRows().filter((row) => selected[Number(row.id)]))
  const selectedCount = createMemo(() => selectedRows().length)
  // Header checkbox reflects/toggles only the CURRENT PAGE — selecting hundreds
  // of off-screen rows by accident (across pages) is a footgun. A "select all N"
  // affordance (below) opts into the whole filtered set on demand.
  const allSelected = createMemo(() => pagedRows().length > 0 && pagedRows().every((row) => selected[Number(row.id)]))
  // Every filtered row (across all pages) is selected.
  const allFilteredSelected = createMemo(() => visibleRows().length > 0 && visibleRows().every((row) => selected[Number(row.id)]))
  // Offer the cross-page "select all N" only once the visible page is fully
  // picked and there is more to select (the Gmail / Groups pattern).
  const canSelectAllFiltered = createMemo(() => allSelected() && !allFilteredSelected() && visibleRows().length > pagedRows().length)
  const [bulkBusy, setBulkBusy] = createSignal(false)
  // `indeterminate` is a DOM property (no HTML attribute), so drive it via a ref
  // + a reactive computed rather than JSX.
  let selectAllEl: HTMLInputElement | undefined
  const someSelected = (): boolean => selectedCount() > 0 && !allSelected()
  createComputed(() => {
    if (selectAllEl) {
      selectAllEl.indeterminate = someSelected()
    }
  })

  const toggleRow = (rowId: number, on: boolean) => setSelected(rowId, on)
  // The header checkbox toggles only the current page; selections on other pages
  // are preserved (selection persists across paging/filtering).
  function toggleAll(on: boolean) {
    const updates: Record<number, boolean> = {}
    for (const row of pagedRows()) {
      updates[Number(row.id)] = on
    }
    setSelected(updates)
  }
  // Opt in to the whole filtered set (across pages) — the "select all N" action.
  function selectAllFiltered() {
    const updates: Record<number, boolean> = {}
    for (const row of visibleRows()) {
      updates[Number(row.id)] = true
    }
    setSelected(updates)
  }
  function clearSelection() {
    setSelected(reconcile({}))
  }

  // Run an async op over each selected row. Each row is deselected as it
  // succeeds, so on a mid-way failure the failed + unprocessed rows stay selected
  // (clear feedback); refresh always runs so the grid reflects partial success.
  async function runBulk(action: (row: Row) => Promise<void>, successMessage: () => string) {
    const targets = selectedRows()
    if (targets.length === 0 || bulkBusy()) {
      return
    }
    setBulkBusy(true)
    setError('')
    try {
      for (const row of targets) {
        await action(row)
        setSelected(Number(row.id), false)
      }
      flashNotice(successMessage())
    } catch (caught) {
      setError(apiErrorMessage(caught, m.app_load_error()))
    } finally {
      await refreshAfterMutation()
      setBulkBusy(false)
    }
  }

  function bulkSetActive(active: boolean) {
    const { saveEndpoint, toForm, toPayload } = props.descriptor
    void runBulk(async (row) => {
      try {
        noteAnsweredVersion(await postJson<unknown>(saveEndpoint, withVersion(toPayload({ ...toForm(row), active }), versionOf(row))))
      } catch (caught) {
        // runBulk fetches the list again once every row is done.
        forgetOnConflict(caught, Number(row.id))
        throw caught
      }
    }, () => m.admin_saved())
  }
  function bulkDelete() {
    if (bulkBusy() || !window.confirm(m.admin_bulk_delete_confirm({ count: String(selectedCount()) }))) {
      return
    }
    // Hoist the (reactive) descriptor reads out of the per-row closure; most
    // entities delete by numeric id, others by deletePayload. Each names the
    // version its row was listed with (#1159).
    const { deleteEndpoint, deletePayload } = props.descriptor
    void runBulk(async (row) => {
      try {
        await postJson(deleteEndpoint, withVersion(deletePayload?.(row) ?? { id: row.id }, versionOf(row)))
      } catch (caught) {
        // runBulk fetches the list again once every row is done.
        forgetOnStaleDelete(caught, Number(row.id))
        throw caught
      }
      answeredVersions.delete(Number(row.id))
    }, () => m.admin_deleted())
  }

  const fieldFor = (colKey: string): FieldDef | undefined => props.descriptor.fields.find((field) => field.name === colKey)

  function isColInlineEditable(colKey: string): boolean {
    if (props.descriptor.editable === false) {
      return false
    }
    const field = fieldFor(colKey)

    return field !== undefined && INLINE_TYPES.has(field.type) && field.lockedOnEdit !== true
  }

  const inlineEditable = (col: ColumnDef): boolean => isColInlineEditable(col.key)

  // The shared spreadsheet-edit controller (per-row drafts, save-on-row-leave);
  // gridNav stays the roving-tabindex owner. A row saves the whole entity.
  const editor = createInlineGridEdit({
    rows: visibleRows,
    fieldFor,
    isInlineEditable: isColInlineEditable,
    seedDraft: (row) => props.descriptor.toForm(row),
    saveRow: async (draft, row) => {
      // The version the edit started from, not that of a row refetched since.
      const payload = withVersion(props.descriptor.toPayload({ ...draft }), versionOf(editor.editedFrom(row)))
      let saved: unknown
      try {
        saved = await postJson<unknown>(props.descriptor.saveEndpoint, payload)
      } catch (caught) {
        await refreshOnConflict(caught, Number(row.id))
        throw caught
      }
      noteAnsweredVersion(saved)
      const persistedId = (saved as { id?: unknown } | null | undefined)?.id
      const persisted = typeof persistedId === 'number' ? { ...row, ...(saved as Row) } : undefined
      // A save that re-keys its row (a new row's temporary id) lists it under the
      // new id at once, from the save's own answer: if the refetch below fails,
      // the grid must not keep the row under the id it left, where the next edit
      // would name a record that does not exist. Only a re-keyed row is written:
      // the save endpoints answer in shapes that differ from their list rows, and
      // an existing record keeps its id, so the stale row stays editable.
      const rekeyed = persisted !== undefined && persistedId !== Number(row.id)
      if (rekeyed) {
        replaceListedRow(Number(row.id), persisted)
      }
      await refreshAfterMutation()

      // Hand the controller the persisted row of a re-keyed save, so edits made
      // during the save follow the row there, even when the refetch above
      // failed. Any other save hands over no row: the controller then takes an
      // edit made during the save over the refetched list, which can hold a
      // change another admin made after this save was stored (the answer cannot).
      return rekeyed ? persisted : undefined
    },
    onModalActivate: (row) => { openForm(row); return true },
    // Fields that belong together follow a committed cell, as in the dialog.
    onCommit: (id, colKey, value) => {
      const linked = props.descriptor.linkFields?.(colKey, (field) => (field === colKey ? value : editor.draftValue(id, field)), props.options) ?? {}
      for (const [field, linkedValue] of Object.entries(linked)) {
        if (linkedValue !== undefined) {
          editor.setDraftField(id, field, linkedValue)
        }
      }
    },
    onSaved: () => flashNotice(m.admin_saved()),
    saveErrorMessage: (caught) => apiErrorMessage(caught, m.app_load_error()),
    // A leave notice names the row as the user left it: by the draft, so a
    // renamed row is not named by the value the list still holds, and by its
    // id when the draft leaves the label empty.
    describeRow: (draft, row) => {
      const label = props.descriptor.rowLabel({ ...row, ...draft }).trim()

      return label === '' ? `#${String(row.id)}` : label
    },
    // Required fields must be filled for the row to auto-save; an empty one is
    // hinted (border) until then. A select/relation "none" is 0; for a numeric
    // field 0 is a real value, so it isn't treated as empty.
    invalidFields: (draft) => props.descriptor.fields
      .filter((field) => field.required === true)
      .filter((field) => {
        const value = draft[field.name]
        if (value === undefined || value === null || value === '') {
          return true
        }

        return field.type === 'select' && value === 0
      })
      .map((field) => field.name),
  })

  // A cell shows the committed draft value (through the column's own formatter)
  // while the row is dirty, else the persisted value.
  const displayText = (row: Row, col: ColumnDef): string => shownText(editor.overlayRow(row), col)

  // ---- Column sizing + "fit columns to width" (#1027) ---------------------
  // Widths per column from min/max rules, low-priority columns hidden while the
  // grid does not fit (user-switchable, persisted per browser), a polite
  // announcement when the hidden set changes on toggle or resize.
  const [fitColumns, setFitColumnsSignal] = createSignal(getFitColumns())
  const [fitAnnouncement, setFitAnnouncement] = createSignal('')
  const columnLabel = (key: string): string => props.descriptor.columns.find((col) => col.key === key)?.label() ?? key
  const layout = createAdminTableLayout({
    columns: () => props.descriptor.columns,
    fit: fitColumns,
    onAnnounce: (keys) => {
      const text = keys.length === 0
        ? m.admin_fit_all_visible()
        : m.admin_fit_hidden_announce({ count: String(keys.length), columns: keys.map(columnLabel).join(', ') })
      // Clear first and write in the next frame: the same text twice in a row
      // (off → on → off) would otherwise leave the DOM untouched, and a screen
      // reader announces nothing the second time.
      setFitAnnouncement('')
      requestAnimationFrame(() => setFitAnnouncement(text))
    },
  })
  const hiddenCols = createMemo(() => new Set(layout.hidden()))
  const isColHidden = (key: string): boolean => hiddenCols().has(key)
  function toggleFitColumns(on: boolean): void {
    setFitColumns(on)
    setFitColumnsSignal(on)
    layout.relayout('toggle')
  }
  // The tooltip's text: what the cell shows, through the column's own formatter
  // (chip labels joined with ", " instead of glued together).
  function cellTipText(cell: HTMLElement): string {
    const rowId = Number(cell.dataset.rowId)
    const row = pagedRows().find((candidate) => Number(candidate.id) === rowId)
    const col = props.descriptor.columns.find((candidate) => candidate.key === cell.dataset.colKey)
    if (row === undefined || col === undefined) {
      return cell.textContent ?? ''
    }
    const field = fieldFor(col.key)
    if (field !== undefined && (field.type === 'select' || field.type === 'multiselect')) {
      const options = fieldSelectOptions(field, props.options)
      const labels = chipValues(editor.overlayRow(row)[col.key])
        .map((value) => options.find((option) => String(option.value) === String(value))?.label ?? String(value))

      return labels.join(', ')
    }

    return displayText(row, col)
  }

  function openForm(row: Row | null) {
    setError('')
    setFieldErrors({})
    // If the row has a pending inline draft, the modal takes it over: seed from
    // the draft (not the now-stale list row) and drop the inline draft + open
    // editor so the inline and modal paths can't both save the same row.
    const rowId = row !== null ? Number(row.id) : 0
    // Read before takeDraft: a taken-over draft saves from the row it was opened on.
    editingRowId = rowId
    editingVersion = row !== null ? versionOf(editor.editedFrom(row)) : undefined
    const draft = rowId ? editor.takeDraft(rowId) : undefined
    const form = draft ?? props.descriptor.toForm(row)
    // reconcile replaces every key (and drops stale ones) in one diffed update.
    setValues(reconcile(form))
    setEditing(form)
  }

  // The sidebar admin menu's "+" navigates here and asks (once) for the add form.
  // The shell remounts per entity (keyed), so this fires for the right entity.
  // The sidebar admin menu's "+" hands its entity here. Observe it reactively so
  // it fires both when the shell mounts (cross-entity navigation) AND when the
  // value changes while already mounted (clicking "+" for the current entity,
  // which does not remount the shell). Defer one frame: toggling the dialog open
  // synchronously during the shell's own mount tick races the dialog machine.
  createComputed(() => {
    if (pendingAdd() === props.descriptor.key) {
      clearPendingAdd()
      requestAnimationFrame(() => openForm(null))
    }
  })

  function setField(name: string, value: FormValues[string]) {
    setValues(name, value)
    const current: FormValues = { ...values }
    const linked = props.descriptor.linkFields?.(name, (field) => current[field], props.options) ?? {}
    for (const [field, linkedValue] of Object.entries(linked)) {
      if (linkedValue !== undefined) {
        setValues(field, linkedValue)
      }
    }
  }

  async function submit(event: SubmitEvent) {
    event.preventDefault()
    if (saving()) {
      return
    }
    setError('')
    const errors = props.descriptor.validate?.({ ...values }, editing() ?? {}) ?? {}
    setFieldErrors(errors)
    // A number field holding text that is not a number keeps the last valid
    // number in the form values. The browser stops that submit, except in a form
    // with its own validate (novalidate), so count such fields here too.
    const invalidNumbers = [...(formEl?.querySelectorAll<HTMLInputElement>('input[data-number-field]') ?? [])].filter((input) => !input.validity.valid).length
    const count = Object.keys(errors).length + invalidNumbers
    if (count > 0) {
      setError(count === 1 ? m.admin_form_errors_one() : m.admin_form_errors_many({ count: String(count) }))
      formEl?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()

      return
    }

    setSaving(true)
    try {
      noteAnsweredVersion(await postJson<unknown>(props.descriptor.saveEndpoint, withVersion(props.descriptor.toPayload({ ...values }), formVersion())))
      await refreshAfterMutation()
      setEditing(null)
      flashNotice(m.admin_saved())
    } catch (caught) {
      await refreshOnConflict(caught, editingRowId)
      setError(apiErrorMessage(caught, m.app_load_error()))
    } finally {
      setSaving(false)
    }
  }

  async function remove(row: Row) {
    if (!window.confirm(`${m.admin_delete_confirm()}\n${props.descriptor.rowLabel(row)}`)) {
      return
    }
    const rowId = Number(row.id)
    try {
      // The version the row was listed with (#1159): a record another admin
      // changed or deleted since is refused instead of removed.
      await postJson(props.descriptor.deleteEndpoint, withVersion(props.descriptor.deletePayload?.(row) ?? { id: row.id }, versionOf(row)))
      answeredVersions.delete(rowId)
      await refreshAfterMutation()
      // Drop any pending inline edit for the row that no longer exists.
      editor.takeDraft(rowId)
      flashNotice(m.admin_deleted())
    } catch (caught) {
      if (forgetOnStaleDelete(caught, rowId)) {
        await refreshAfterMutation()
      }
      setError(apiErrorMessage(caught, m.app_load_error()))
    }
  }

  // Admin break-glass (ADR-018 D2): clear a user's TOTP + backup codes so they
  // can re-enrol after losing their authenticator. Confirmed because it lowers
  // that account's protection to password-only.
  async function resetTwoFactor(row: Row) {
    const endpoint = props.descriptor.resetTwoFactorEndpoint
    if (endpoint === undefined || !window.confirm(`${m.admin_reset_2fa_confirm()}\n${props.descriptor.rowLabel(row)}`)) {
      return
    }
    try {
      await postJson(endpoint, { id: row.id })
      await refreshAfterMutation()
      flashNotice(m.admin_2fa_reset())
    } catch (caught) {
      setError(apiErrorMessage(caught, m.app_load_error()))
    }
  }

  // Jira subticket sync (parity with the legacy admin). Per-row: re-pull one
  // project's sub-issues into its read-only `subtickets` column, then refresh so
  // the updated list shows. A project without a ticket system 400s → inline error.
  async function syncSubtickets(row: Row) {
    const build = props.descriptor.syncSubticketsEndpoint
    if (build === undefined) {
      return
    }
    setError('')
    try {
      const result = await postJson<{ success?: boolean; subtickets?: string[] }>(build(row), {})
      await refreshAfterMutation()
      flashNotice(m.admin_subtickets_synced({ count: String(result?.subtickets?.length ?? 0) }))
    } catch (caught) {
      setError(apiErrorMessage(caught, m.app_load_error()))
    }
  }

  // Toolbar: sync the subtickets of all active Jira projects with a ticket number in
  // one pass. Confirmed because it asks Jira for each of them and can take a while.
  // The server stops before its time for one request ends and names the projects it
  // did not get to; the page then syncs those one by one, with a progress bar.
  const [syncAllError, setSyncAllError] = createSignal('')
  const [syncAllFailures, setSyncAllFailures] = createSignal<SyncFailure[]>([])
  const [syncAllPending, setSyncAllPending] = createSignal(false)
  const [syncAllProgress, setSyncAllProgress] = createSignal<{ done: number; total: number } | null>(null)
  const [syncAllStopped, setSyncAllStopped] = createSignal(false)
  let syncAllButton: HTMLButtonElement | undefined
  let syncAllStopButton: HTMLButtonElement | undefined
  let leftThePage = false
  onCleanup(() => { leftThePage = true })

  async function syncUntried(untried: UntriedProject[], done: number): Promise<FailedProject[]> {
    const build = props.descriptor.syncSubticketsEndpoint
    if (build === undefined || untried.length === 0) {
      return []
    }
    setSyncAllStopped(false)
    setSyncAllProgress({ done, total: done + untried.length })
    const failed = await syncOneByOne(untried, {
      sync: (id) => postJson(build({ id }), {}),
      onDone: () => setSyncAllProgress((now) => now && { ...now, done: now.done + 1 }),
      isStopped: () => leftThePage || syncAllStopped(),
    })
    const stopHadFocus = document.activeElement === syncAllStopButton
    setSyncAllProgress(null)
    if (stopHadFocus) {
      syncAllButton?.focus()
    }

    return failed
  }

  async function syncAllSubtickets() {
    const endpoint = props.descriptor.syncAllSubticketsEndpoint
    if (endpoint === undefined || syncAllPending() || !window.confirm(m.admin_sync_all_confirm())) {
      return
    }
    setSyncAllPending(true)
    setNotice('')
    try {
      // The endpoint answers 200 with { success:false } when at least one project
      // failed (e.g. no token) — report that as a partial result, not a clean sweep.
      const result = await postJson<{ success?: boolean; synced?: number; failed?: FailedProject[]; not_tried?: UntriedProject[] }>(endpoint, {})
      const untried = result?.not_tried ?? []
      const failed = [...(result?.failed ?? [])]
      failed.push(...await syncUntried(untried, (result?.synced ?? 0) + failed.length))
      await refreshAfterMutation()
      if (failed.length > 0 || (result?.success === false && untried.length === 0)) {
        setSyncAllError(m.admin_subtickets_synced_partial())
        setSyncAllFailures(groupByReason(failed))
      } else {
        setSyncAllError('')
        setSyncAllFailures([])
        flashNotice(m.admin_subtickets_synced_all())
      }
    } catch (caught) {
      setSyncAllError(apiErrorMessage(caught, m.app_load_error()))
      setSyncAllFailures([])
      // A run that ended early has stored the projects before the failure.
      await refreshAfterMutation()
    } finally {
      setSyncAllPending(false)
    }
  }

  let searchEl: HTMLInputElement | undefined

  return (
    <div class="admin-crud">
      <div class="admin-crud-toolbar">
        <button type="button" class="primary-button" data-keyboard-add aria-keyshortcuts="Alt+A" onClick={() => openForm(null)}>
          {m.admin_add()}
        </button>
        {/* Bulk-action bar sits inline in the toolbar (between Add and the filter)
            so selecting rows doesn't insert a new line that shoves the table down. */}
        <Show when={selectedCount() > 0}>
          <div class="admin-bulk-bar" role="region" aria-label={m.admin_bulk_actions()} aria-busy={bulkBusy() ? 'true' : undefined}>
            <div class="admin-bulk-headline">
              <span class="admin-bulk-count" role="status" aria-live="polite">{m.admin_bulk_selected({ count: String(selectedCount()) })}</span>
              <Show when={canSelectAllFiltered()}>
                <button type="button" class="link-button admin-bulk-selectall" onClick={() => selectAllFiltered()}>
                  {m.admin_bulk_select_all_filtered({ count: String(visibleRows().length) })}
                </button>
              </Show>
            </div>
            <Show when={hasActiveField()}>
              <button type="button" class="action-button" aria-disabled={bulkBusy() ? 'true' : undefined} onClick={() => bulkSetActive(true)}>{m.admin_bulk_activate()}</button>
              <button type="button" class="action-button" aria-disabled={bulkBusy() ? 'true' : undefined} onClick={() => bulkSetActive(false)}>{m.admin_bulk_deactivate()}</button>
            </Show>
            <button type="button" class="action-button is-icon" disabled={bulkBusy()} aria-label={m.admin_bulk_export()} title={m.admin_bulk_export()} onClick={() => exportCsv(selectedRows())}><DownloadIcon /></button>
            <button type="button" class="link-button is-icon is-danger" aria-disabled={bulkBusy() ? 'true' : undefined} aria-label={m.admin_delete()} title={m.admin_delete()} onClick={() => bulkDelete()}><TrashIcon /></button>
            <button type="button" class="link-button" disabled={bulkBusy()} onClick={() => clearSelection()}>{m.admin_bulk_clear()}</button>
          </div>
        </Show>
        {/* The entity help shares the bulk bar's slot (right after Add) and steps
            aside the moment a selection turns the bulk bar on — so it never adds a
            line that shoves the table down. */}
        <Show when={selectedCount() === 0 && props.descriptor.description !== undefined}>
          <p class="admin-intro">{props.descriptor.description?.()}</p>
        </Show>
        <Show when={selectedCount() === 0}>
          <RelationsPopover entity={props.descriptor.key} />
        </Show>
        <Show when={notice()}>
          <span role="status" class="form-status is-ok">{notice()}</span>
        </Show>
        <input
          ref={(el) => { searchEl = el }}
          type="search"
          class="admin-filter"
          placeholder={m.admin_filter()}
          aria-label={m.admin_filter()}
          aria-keyshortcuts="/"
          value={filter()}
          onInput={(event) => setFilter(event.currentTarget.value)}
          onKeyDown={(event) => {
            // The *active* entity, not merely the first (a grouped selector
            // would match the first DOM element of either kind).
            const subnav = () => document.querySelector<HTMLElement>('.admin-subnav-link[aria-current="page"]')
              ?? document.querySelector<HTMLElement>('.admin-subnav-link')
            if (event.key === 'ArrowUp') {
              // ArrowUp hands focus up to the entity sub-navigation (ArrowDown
              // back into the table is handled globally in header.ts).
              const el = subnav()
              if (el !== null) {
                event.preventDefault()
                el.focus()
              }
            } else if (event.key === 'Escape') {
              // Conventional Escape: clear the filter if it has text, else leave
              // the field back up to the sub-nav — never descend into the grid.
              event.preventDefault()
              if (filter() !== '') {
                setFilter('')
              } else {
                subnav()?.focus()
              }
            }
          }}
        />
        <Show when={hasActiveField()}>
          <label class="field-check admin-inactive-toggle">
            <input type="checkbox" checked={!hideInactive()} onInput={(event) => setHideInactive(!event.currentTarget.checked)} />
            <span>{m.admin_show_inactive()}</span>
          </label>
        </Show>
        <AdminFitControl
          checked={fitColumns()}
          onToggle={toggleFitColumns}
          hiddenLabels={layout.hidden().map(columnLabel)}
          announcement={fitAnnouncement()}
        />
        <button type="button" class="action-button is-icon" aria-label={m.admin_export_csv()} title={m.admin_export_csv()} onClick={() => exportCsv(visibleRows())} disabled={visibleRows().length === 0}>
          <DownloadIcon />
        </button>
        <Show when={props.descriptor.importAction}>
          {(action) => (
            <button type="button" class="action-button" onClick={() => { setImportError(''); setImporting(true) }}>
              {action().label()}
            </button>
          )}
        </Show>
        <Show when={props.descriptor.syncAllSubticketsEndpoint !== undefined}>
          <button ref={syncAllButton} type="button" class="action-button" aria-disabled={syncAllPending()} onClick={() => void syncAllSubtickets()}>
            {m.admin_sync_all_subtickets()}
          </button>
        </Show>
      </div>

      <Show when={syncAllProgress()}>
        {(progress) => (
          <div class="admin-sync-progress">
            <label>
              {m.admin_sync_progress({ done: String(progress().done), total: String(progress().total) })}
              <progress value={progress().done} max={progress().total} />
            </label>
            <button ref={syncAllStopButton} type="button" class="action-button" aria-disabled={syncAllStopped()} onClick={() => setSyncAllStopped(true)}>
              {m.admin_sync_stop()}
            </button>
          </div>
        )}
      </Show>

      {/* Shell-level errors (e.g. a failed bulk action) as a prominent full-width
          banner — the old inline toolbar text was easy to miss. */}
      <Show when={syncAllError()}>
        <div class="admin-error-banner" role="alert">
          <p>{syncAllError()}</p>
          <Show when={syncAllFailures().length > 0}>
            <ul>
              <For each={syncAllFailures()}>
                {(failure) => <li><strong>{failure.projects.join(', ')}</strong>: <SyncFailureReason text={failure.reason} /></li>}
              </For>
            </ul>
          </Show>
        </div>
      </Show>
      <Show when={error()}>
        <p class="admin-error-banner" role="alert"><SyncFailureReason text={error()} /></p>
      </Show>

      <Show when={!list.isError} fallback={<p role="alert">{m.app_load_error()}</p>}>
        {/* A focusable, named region: the grid scrolls inside it on both axes, so
            the header row and the actions column can stay put (#1027). */}
        <div
          class={layout.overflowEnd() ? 'table-scroll has-overflow-end' : 'table-scroll'}
          ref={(el) => { layout.setScroller(el) }}
          tabindex="0"
          role="region"
          aria-label={m.admin_table_region({ entity: props.descriptor.title() })}
          onScroll={() => layout.onScroll()}
        >
          <table
            class="data-table admin-table"
            ref={(el) => { editor.setTableEl(el); layout.setTable(el) }}
            onFocusIn={editor.onTableFocusIn}
            onFocusOut={editor.onTableFocusOut}
            use:gridNav={{
              items: pagedRows,
              hiddenColumns: () => layout.hidden(),
              onExit: (dir) => { if (dir === 'up') searchEl?.focus() },
              onActivate: editor.onActivate,
              moveRef: (handle) => { editor.setMoveHandle(handle) },
              // Space ticks/unticks the cursor row (one keystroke, any cell).
              onRowSelectToggle: (cell) => {
                const id = Number(cell.getAttribute('data-row-id'))
                // A missing/non-numeric data-row-id yields NaN (NaN <= 0 is
                // false), so test for a positive integer to avoid a NaN key.
                if (!Number.isInteger(id) || id <= 0) {
                  return false
                }
                toggleRow(id, !selected[id])

                return true
              },
              // PageUp on the top row → previous page, PageDown on the bottom
              // row → next page (one keystroke, no scrolling to the pager).
              onPageEdge: (direction) => {
                const target = direction === 'prev' ? page() - 1 : page() + 1
                if (target < 0 || target >= pageCount()) {
                  return false
                }
                setPage(target)

                return true
              },
            }}
          >
            <thead>
              <tr>
                <th scope="col" class="boolean admin-select-col">
                  <input
                    ref={(el) => { selectAllEl = el; el.indeterminate = someSelected() }}
                    type="checkbox"
                    aria-label={m.admin_select_all()}
                    checked={allSelected()}
                    onInput={(event) => toggleAll(event.currentTarget.checked)}
                  />
                </th>
                <For each={props.descriptor.columns}>
                  {(col) => (
                    <th
                      scope="col"
                      classList={{ numeric: col.align === 'right', boolean: col.align === 'center' }}
                      aria-sort={ariaSort(col.key)}
                      data-col-key={col.key}
                      data-col-hidden={isColHidden(col.key) ? '' : undefined}
                    >
                      <button type="button" class="th-sort" onClick={() => toggleSort(col.key)}>
                        <span>{col.label()}</span>
                        <span class="th-sort-glyph" aria-hidden="true">{sortGlyph(col.key)}</span>
                      </button>
                    </th>
                  )}
                </For>
                <th scope="col" class="admin-actions-col">{m.admin_actions()}</th>
              </tr>
            </thead>
            <tbody>
              <For each={pagedRows()}>
                {(row) => (
                  <>
                  <tr aria-busy={editor.savingRows[Number(row.id)] ? 'true' : undefined} classList={{ 'is-selected': Boolean(selected[Number(row.id)]), 'is-dirty': editor.isDirty(Number(row.id)) }}>
                    <td class="boolean admin-select-col" data-row-id={String(Number(row.id))}>
                      <input
                        type="checkbox"
                        aria-label={m.admin_select_row({ label: props.descriptor.rowLabel(row) })}
                        checked={Boolean(selected[Number(row.id)])}
                        onInput={(event) => toggleRow(Number(row.id), event.currentTarget.checked)}
                      />
                    </td>
                    <For each={props.descriptor.columns}>
                      {(col) => {
                        const rowId = Number(row.id)
                        const editable = (): boolean => inlineEditable(col)
                        // A column whose field is modal-only (multiselect / locked
                        // relation) still opens the full form on double-click.
                        const modalOnly = (): boolean => !editable() && fieldFor(col.key) !== undefined
                        const fieldType = fieldFor(col.key)?.type
                        // Single-line editors overlay a hidden ghost of the value (below)
                        // so opening one can't re-flow the auto-layout column.
                        const overlayEditor = fieldType !== undefined && INLINE_OVERLAY_TYPES.has(fieldType)

                        return (
                          <td
                            classList={{ numeric: col.align === 'right', boolean: col.align === 'center', 'is-editable': editable(), 'is-invalid': editor.fieldInvalid(rowId, col.key) }}
                            data-row-id={String(rowId)}
                            data-col-key={col.key}
                            data-col-hidden={isColHidden(col.key) ? '' : undefined}
                            data-inline-editing={editor.isEditing(rowId, col.key) ? '' : undefined}
                            aria-label={editor.isEditing(rowId, col.key) ? col.label() : undefined}
                            onDblClick={() => {
                              if (editable()) {
                                editor.beginEdit(rowId, col.key)
                              } else if (modalOnly()) {
                                openForm(row)
                              }
                            }}
                          >
                            <Show
                              when={editor.isEditing(rowId, col.key)}
                              fallback={
                                col.boolean
                                  ? <BoolDot on={Boolean(editor.overlayRow(row)[col.key])} />
                                  : fieldType === 'select' || fieldType === 'multiselect'
                                    ? <ReadonlyChips values={chipValues(editor.overlayRow(row)[col.key])} options={fieldSelectOptions(fieldFor(col.key)!, props.options)} />
                                    : (
                                        <>
                                          {displayText(row, col)}
                                          <Show when={col.warn?.(editor.overlayRow(row)) ?? false}>
                                            <span class="cell-warn" title={m.admin_abbr_duplicate()} aria-label={m.admin_abbr_duplicate()}>⚠</span>
                                          </Show>
                                        </>
                                      )
                              }
                            >
                              <Show
                                when={fieldType === 'select' || fieldType === 'multiselect'}
                                fallback={
                                  <>
                                    {/* Hidden ghost holds the column width so the overlaying
                                        single-line editor can't make the table re-flow. */}
                                    <Show when={overlayEditor}>
                                      <span class="inline-ghost" aria-hidden="true">{displayText(row, col)}</span>
                                    </Show>
                                    <InlineEditor
                                      field={fieldFor(col.key)!}
                                      label={col.label()}
                                      initial={editor.draftValue(rowId, col.key) ?? ''}
                                      seed={editor.seedChar()}
                                      options={props.options}
                                      onCommit={editor.commitCell}
                                      onCancel={editor.cancelCell}
                                      onPendingChange={editor.notePendingInput}
                                    />
                                  </>
                                }
                              >
                                {/* Ghost holds the column width so the overlaying single-select
                                    editor can't re-flow the table (multi-select wraps in flow). */}
                                <Show when={fieldType === 'select'}>
                                  <span class="inline-ghost" aria-hidden="true"><ReadonlyChips values={chipValues(editor.overlayRow(row)[col.key])} options={fieldSelectOptions(fieldFor(col.key)!, props.options)} /></span>
                                </Show>
                                <ChipSelect
                                  field={fieldFor(col.key)!}
                                  label={col.label()}
                                  initial={editor.draftValue(rowId, col.key) ?? (fieldType === 'multiselect' ? [] : '')}
                                  options={props.options}
                                  multiple={fieldType === 'multiselect'}
                                  onCommit={editor.commitCell}
                                  onCancel={editor.cancelCell}
                                />
                              </Show>
                            </Show>
                          </td>
                        )
                      }}
                    </For>
                    {/* data-row-id (no data-col-key → not inline-editable) keeps
                        focusing the row's action buttons "inside the row", so
                        clicking Edit doesn't read as a row-leave and flush. */}
                    <td class="admin-row-actions" data-row-id={String(Number(row.id))}>
                      <Show when={props.descriptor.editable !== false}>
                        <button type="button" class="link-button is-icon" aria-label={m.admin_edit_row({ label: props.descriptor.rowLabel(row) })} title={m.admin_edit()} onClick={() => openForm(row)}>
                          <EditIcon />
                        </button>
                      </Show>
                      <Show when={props.descriptor.resetTwoFactorEndpoint !== undefined && (Boolean(row.totp_enabled) || Number(row.passkeys ?? 0) > 0)}>
                        <button type="button" class="link-button is-icon" aria-label={m.admin_reset_2fa_row({ label: props.descriptor.rowLabel(row) })} title={m.admin_reset_2fa()} onClick={() => void resetTwoFactor(row)}>
                          <ResetIcon />
                        </button>
                      </Show>
                      <Show when={props.descriptor.syncSubticketsEndpoint !== undefined}>
                        <button type="button" class="link-button is-icon" aria-label={m.admin_sync_subtickets_row({ label: props.descriptor.rowLabel(row) })} title={m.admin_sync_subtickets()} onClick={() => void syncSubtickets(row)}>
                          <RefreshIcon />
                        </button>
                      </Show>
                      <button type="button" class="link-button is-icon is-danger" aria-label={m.admin_delete_row({ label: props.descriptor.rowLabel(row) })} title={m.admin_delete()} onClick={() => void remove(row)}>
                        <TrashIcon />
                      </button>
                      {/* Force a full save (shows the full error if it fails). Always rendered as
                          the last action in a reserved slot — only its visibility toggles — so the
                          Edit/Delete icons never shift when a row becomes dirty. */}
                      <button type="button" class="link-button is-icon is-unsaved" classList={{ 'action-slot-hidden': !editor.isDirty(Number(row.id)) }} aria-label={m.admin_save_row({ label: props.descriptor.rowLabel(row) })} title={m.app_save()} onClick={() => void editor.flushRow(Number(row.id))}>
                        <DiskIcon />
                      </button>
                      {/* Drops the row's unsaved edit and shows the row as listed: the way back
                          from a save refused because the record changed meanwhile (#1134). A mouse
                          press keeps focus in the cell: the grid reads focus leaving the cell as
                          leaving the row and saves it first, which disables this button before
                          the click lands. */}
                      <button type="button" class="link-button is-icon is-reset" classList={{ 'action-slot-hidden': !editor.isDirty(Number(row.id)) }} disabled={editor.savingRows[Number(row.id)]} aria-label={m.admin_reset_row({ label: props.descriptor.rowLabel(row) })} title={m.tracking_reset()} onMouseDown={(event) => event.preventDefault()} onClick={() => editor.resetRow(Number(row.id))}>
                        <ResetIcon />
                      </button>
                    </td>
                  </tr>
                  {/* Save error gets its own full-width row beneath the row, near
                      the data and not crammed into the icon-only actions cell. */}
                  <Show when={editor.rowErrors[Number(row.id)]}>
                    <tr class="row-error">
                      <td colspan={props.descriptor.columns.length + 2}>
                        <span role="alert" class="form-status is-error">{editor.rowErrors[Number(row.id)]}</span>
                      </td>
                    </tr>
                  </Show>
                  </>
                )}
              </For>
            </tbody>
          </table>
        </div>
        <CellOverflowTip cellSelector=".admin-table td[data-col-key]" textFor={cellTipText} />
        <Show when={pageCount() > 1}>
          <nav class="admin-pagination" aria-label={m.admin_pagination()}>
            <button type="button" class="action-button" disabled={page() <= 0} onClick={() => setPage((p) => Math.max(0, p - 1))}>
              {m.admin_page_prev()}
            </button>
            <span class="admin-page-status" role="status" aria-live="polite">
              {m.admin_page_status({ page: String(Math.min(page(), pageCount() - 1) + 1), pages: String(pageCount()), total: String(visibleRows().length) })}
            </span>
            <button type="button" class="action-button" disabled={page() >= pageCount() - 1} onClick={() => setPage((p) => Math.min(pageCount() - 1, p + 1))}>
              {m.admin_page_next()}
            </button>
          </nav>
        </Show>
        <Show when={filter().trim() !== '' && visibleRows().length === 0}>
          <p role="status" class="effort-empty admin-no-matches">{m.admin_no_matches()}</p>
        </Show>
        <Show when={filter().trim() === '' && !list.isPending && visibleRows().length === 0}>
          <p class="effort-empty admin-no-matches">{m.admin_empty()}</p>
        </Show>
      </Show>

      {/* The shared PageDialog (Ark UI) gives the edit form a real focus trap,
          focus-on-open, focus-return to the triggering button, scroll lock and
          Escape/outside dismissal. No header → chrome-less; aria-label names it. */}
      <PageDialog open={editing() !== null} onClose={() => setEditing(null)} ariaLabel={props.descriptor.title()} class={props.descriptor.wideForm === true ? 'modal-wide' : undefined}>
        <form ref={(el) => { formEl = el }} class="stack-form" novalidate={props.descriptor.validate !== undefined} onSubmit={(event) => void submit(event)}>
          <Show
            when={props.descriptor.formBody}
            fallback={
              <For each={props.descriptor.fields}>
                {(field) => <FieldControl field={field} values={values} setField={setField} options={props.options} editing={editing() !== null && Number(values.id ?? 0) > 0} />}
              </For>
            }
          >
            {(body) => (
              <Dynamic
                component={body()}
                values={values}
                initial={editing() ?? {}}
                setField={setField}
                options={props.options}
                errors={fieldErrors()}
                clearError={(name: string) => setFieldErrors((errors) => Object.fromEntries(Object.entries(errors).filter(([key]) => key !== name)))}
              />
            )}
          </Show>
          <div class="form-actions">
            {/* aria-disabled, not disabled: a disabled button drops the keyboard
                focus it holds to <body> while the request runs (WCAG 2.4.3). */}
            <button type="submit" class="primary-button" aria-disabled={saving() ? 'true' : undefined}>
              {saving() ? m.app_saving() : m.app_save()}
            </button>
            <button type="button" class="action-button" onClick={() => setEditing(null)}>{m.admin_cancel()}</button>
            <Show when={error()}>
              <span role="alert" class="form-status is-error">{error()}</span>
            </Show>
          </div>
        </form>
      </PageDialog>

      <Show when={props.descriptor.importAction}>
        {(action) => (
          <PageDialog open={importing()} onClose={() => { setImporting(false); resetImport() }} ariaLabel={action().label()}>
            <form class="stack-form" onSubmit={(event) => void runImport(event)}>
              <p class="settings-section-hint">{action().hint()}</p>
              <label class="field">
                <span>{action().urlLabel()}</span>
                <input type="url" name="url" placeholder="https://…/holidays.ics" value={importUrl()} disabled={importFile() !== null} onInput={(event) => setImportUrl(event.currentTarget.value)} />
              </label>
              <label class="field">
                <span>{action().fileLabel()}</span>
                <input ref={(el) => { fileInputEl = el }} type="file" name="file" accept={action().fileAccept} onChange={(event) => setImportFile(event.currentTarget.files?.[0] ?? null)} />
              </label>
              <div class="form-actions">
                <button type="submit" class="primary-button" aria-disabled={importBusy() ? 'true' : undefined}>
                  {importBusy() ? action().busyLabel() : action().label()}
                </button>
                <button type="button" class="action-button" onClick={() => { setImporting(false); resetImport() }}>{m.admin_cancel()}</button>
                <Show when={importError()}>
                  <span role="alert" class="form-status is-error">{importError()}</span>
                </Show>
              </div>
            </form>
          </PageDialog>
        )}
      </Show>
    </div>
  )
}

/** The optional ⓘ tooltip (hover title + AT aria-label). A real <button> so it's
 *  keyboard-focusable. It always sits BESIDE the field's <label>/<legend>, never
 *  inside: inside a <label> it would be the label's first labelable element, so
 *  the label would name the button and leave the field's control unnamed (#1091). */
function FieldHelp(props: { field: FieldDef }) {
  return (
    <Show when={props.field.help !== undefined}>
      <button type="button" class="field-help" aria-label={props.field.help?.()} title={props.field.help?.()}>ⓘ</button>
    </Show>
  )
}

/** The id that ties a non-checkbox field's <label for> to its control. */
const fieldControlId = (field: FieldDef): string => `field-${field.name}`

/** A field's <label> plus its optional ⓘ tooltip beside it, for the first-child
 *  span of a <div class="field"> (the AccountSection pattern). */
function FieldLabel(props: { field: FieldDef }) {
  return (
    <span class="field-label">
      <label for={fieldControlId(props.field)}>{props.field.label()}</label>
      <FieldHelp field={props.field} />
    </span>
  )
}

function FieldControl(props: {
  field: FieldDef
  values: FormValues
  setField: (name: string, value: FormValues[string]) => void
  options: OptionLookup
  editing: boolean
}) {
  const value = () => props.values[props.field.name]
  const disabled = () => props.editing && props.field.lockedOnEdit === true
  const text = () => String(value() ?? '')

  const selectOptions = createMemo(() => {
    if (props.field.activeOnly !== true || props.field.source === undefined) {
      return fieldSelectOptions(props.field, props.options)
    }
    // Hide deactivated users from assignment selects, but keep whatever is already
    // assigned (a now-inactive lead) so editing the record doesn't silently drop it.
    const current = value()

    return props
      .options(props.field.source)
      .filter((option) => coerceActive(option.active) || option.id === current)
      .map((option) => ({ value: option.id, label: option.label }))
  })

  // Number fields keep the text as typed ("7,5", "7:30") while the form holds
  // the parsed value (7.5), read by the browser's locale. Text that is not a
  // number is kept and flagged, and the form value stays at the last valid
  // number; an empty field means 0. A stored value starts in the browser's
  // notation, so it reads back as itself.
  const [numberDraft, setNumberDraft] = createSignal<string | null>(null)
  const numberInvalid = () => {
    const draft = numberDraft()

    return draft !== null && parseNumberField(draft, props.field.unit) === null
  }
  const numberText = () => {
    const draft = numberDraft()
    if (draft === null) {
      return formatNumberInput(value(), undefined, props.field.unit)
    }
    const parsed = parseNumberField(draft, props.field.unit)

    return parsed === null || parsed === value() ? draft : formatNumberInput(value(), undefined, props.field.unit)
  }
  // The recognized value (or the error) under the field; nothing when empty.
  const numberEchoId = createUniqueId()
  const shownNumberEcho = () => numberEcho(numberText(), props.field.unit)
  const onNumberInput = (input: HTMLInputElement) => {
    const draft = input.value
    setNumberDraft(draft)
    const parsed = parseNumberField(draft, props.field.unit)
    input.setCustomValidity(parsed === null ? numberInvalidMessage(props.field.unit) : '')
    if (parsed !== null) {
      props.setField(props.field.name, parsed)
    }
  }

  const toggleMulti = (optionValue: number, checked: boolean) => {
    const current = new Set((props.values[props.field.name] as number[] | undefined) ?? [])
    if (checked) {
      current.add(optionValue)
    } else {
      current.delete(optionValue)
    }
    props.setField(props.field.name, [...current])
  }

  return (
    <Switch>
      <Match when={props.field.type === 'checkbox'}>
        <div class="field-check-row">
          <label class="field-check-label" for={`field-check-${props.field.name}`}>
            {props.field.label()}
          </label>
          <div class="field-check">
            <input id={`field-check-${props.field.name}`} type="checkbox" checked={Boolean(value())} onInput={(e) => props.setField(props.field.name, e.currentTarget.checked)} />
            <FieldHelp field={props.field} />
          </div>
        </div>
      </Match>
      <Match when={props.field.type === 'multiselect'}>
        <fieldset class="field multiselect" aria-labelledby={`${fieldControlId(props.field)}-legend`}>
          {/* The group is named by the legend's text alone: the help button sits in
              the legend for layout but outside the element the name comes from. */}
          <legend>
            <span class="field-label">
              <span id={`${fieldControlId(props.field)}-legend`}>{props.field.label()}</span>
              <FieldHelp field={props.field} />
            </span>
          </legend>
          <For each={selectOptions()}>
            {(option) => (
              <label class="field-check">
                <input
                  type="checkbox"
                  checked={((value() as number[] | undefined) ?? []).includes(Number(option.value))}
                  onInput={(e) => toggleMulti(Number(option.value), e.currentTarget.checked)}
                />
                <span>{option.label}</span>
              </label>
            )}
          </For>
        </fieldset>
      </Match>
      <Match when={props.field.type === 'select'}>
        <div class="field">
          <FieldLabel field={props.field} />
          <select
            id={fieldControlId(props.field)}
            required={props.field.required}
            disabled={disabled()}
            value={props.field.stringValue ? String(value() ?? '') : Number(value() ?? 0)}
            onInput={(e) => props.setField(props.field.name, props.field.stringValue ? e.currentTarget.value : Number(e.currentTarget.value))}
          >
            <option value={props.field.stringValue ? '' : 0}>—</option>
            <For each={selectOptions()}>{(option) => <option value={option.value}>{option.label}</option>}</For>
          </select>
        </div>
      </Match>
      <Match when={props.field.type === 'textarea'}>
        <div class="field">
          <FieldLabel field={props.field} />
          <textarea id={fieldControlId(props.field)} disabled={disabled()} value={text()} onInput={(e) => props.setField(props.field.name, e.currentTarget.value)} />
        </div>
      </Match>
      <Match when={props.field.type === 'date'}>
        <div class="field">
          <FieldLabel field={props.field} />
          <DateField
            id={fieldControlId(props.field)}
            value={text()}
            onChange={(iso) => props.setField(props.field.name, iso)}
            calendar
            required={props.field.required}
            disabled={disabled()}
          />
        </div>
      </Match>
      <Match when={props.field.type === 'password'}>
        <div class="field">
          <FieldLabel field={props.field} />
          <input
            id={fieldControlId(props.field)}
            type="password"
            autocomplete="new-password"
            required={props.field.required}
            disabled={disabled()}
            value={text()}
            onInput={(e) => props.setField(props.field.name, e.currentTarget.value)}
          />
        </div>
      </Match>
      <Match when={props.field.type === 'number'}>
        {/* A text input, not type="number": the native control's default step of 1
            refuses 7.2 hours, and it cannot take the German decimal comma (#1075).
            The typed text stays as typed; the form value is the parsed number. */}
        <div class="field">
          <FieldLabel field={props.field} />
          <input
            id={fieldControlId(props.field)}
            type="text"
            // Hours get the full keyboard, so a phone can type "7:30"; submit()
            // finds number fields by data-number-field, not by the keypad.
            inputmode={props.field.unit === 'hours' ? undefined : 'decimal'}
            data-number-field=""
            autocomplete="off"
            required={props.field.required}
            disabled={disabled()}
            aria-invalid={numberInvalid() ? 'true' : undefined}
            placeholder={numberPlaceholder(props.field.unit)}
            aria-describedby={shownNumberEcho() !== null ? numberEchoId : undefined}
            value={numberText()}
            onInput={(e) => onNumberInput(e.currentTarget)}
          />
          {/* aria-hidden keeps the echo from being read a second time as page
              text; aria-describedby still reads it as the input's
              description. */}
          <Show when={shownNumberEcho()}>
            {(echo) => <span id={numberEchoId} class={echo().invalid ? 'field-hint field-echo is-invalid' : 'field-hint field-echo'} aria-hidden="true">{echo().text}</span>}
          </Show>
        </div>
      </Match>
      <Match when={true}>
        <div class="field">
          <FieldLabel field={props.field} />
          <input
            id={fieldControlId(props.field)}
            type="text"
            required={props.field.required}
            disabled={disabled()}
            value={text()}
            onInput={(e) => props.setField(props.field.name, e.currentTarget.value)}
          />
        </div>
      </Match>
    </Switch>
  )
}

