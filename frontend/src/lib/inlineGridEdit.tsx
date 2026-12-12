/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { createEffect, createMemo, createSignal, createUniqueId, For, Match, onCleanup, onMount, Show, Switch, untrack, type Accessor } from 'solid-js'
import { createStore, produce } from 'solid-js/store'

import type { FieldDef, FormValues, OptionLookup } from '../admin/types'
import { DatePopover } from '../components/DatePopover'
import { isRealIsoDate, type DateFormatPref } from './dateFormat'
import { dateGhost, parseDateInput } from './dateInput'
import { describeNumber, formatNumberInput, numberExample, parseNumberField, type NumberUnit } from './decimal'
import { isoDate } from './format'
import { getEnterBehavior } from './gridEditPref'
import { holdGridLeave, reportGridLeaveFailure } from './gridLeaveNotice'
import type { ActivateKey, GridMoveHandle } from './gridNavigation'
import { m } from '../paraglide/messages.js'
import { getLocale } from '../paraglide/runtime.js'

/** Where the grid cursor goes after a cell commits. */
type CommitDirection = 'down' | 'left' | 'right' | 'stay' | 'next'

export type Row = Record<string, unknown>

// The inline grid date editor is ISO-only: it shows the ISO value + a fixed
// "YYYY-MM-DD" placeholder, so it must PARSE keystrokes ISO-first regardless of
// the user's display-format preference (which only governs read-only leaves and
// the modal form). Pinning to this pref keeps the parse order matching the
// affordance the cell shows.
const ISO_PREF: DateFormatPref = { mode: 'iso', pattern: '' }

// Field types that get a compact in-cell editor; everything else (multiselect,
// locked relation columns) stays modal-only.
export const INLINE_TYPES = new Set<FieldDef['type']>(['text', 'number', 'date', 'checkbox', 'select', 'multiselect'])

// Single-line editors that overlay the cell (absolutely positioned over a hidden
// "ghost" of the value, which holds the column width) so opening them can't make
// the auto-layout table re-flow the column. Checkbox and multiselect editors stay
// in flow (they aren't single-line text and size differently).
export const INLINE_OVERLAY_TYPES = new Set<FieldDef['type']>(['text', 'number', 'date'])

/** The message for number field text that is not a number, naming what the
 *  field accepts. */
export function numberInvalidMessage(unit?: NumberUnit): string {
  return unit === 'hours' ? m.admin_hours_invalid({ example: formatNumberInput(7.5) }) : m.admin_number_invalid({ example: numberExample() })
}

/** The placeholder of a number field: an example in the browser's notation. */
export function numberPlaceholder(unit?: NumberUnit): string {
  return m.admin_number_placeholder({ example: numberExample(unit) })
}

/** The echo under a number field: the recognized value ("= 07:30 h",
 *  "= 1,5"), the error for text that is not a number, or null when empty. */
export function numberEcho(raw: string, unit?: NumberUnit): { text: string; invalid: boolean } | null {
  const description = describeNumber(raw, unit)
  if (description.state === 'empty') {
    return null
  }
  if (description.state === 'invalid') {
    return { text: numberInvalidMessage(unit), invalid: true }
  }

  if (unit !== 'hours') {
    return { text: m.admin_number_echo({ value: description.text }), invalid: false }
  }
  const echo = m.admin_hours_echo({ duration: description.text })

  // Hours that are no whole minute show the decimal that is saved: "= 08:00 h (7,999)".
  return { text: description.exact === undefined ? echo : echo + ' (' + description.exact + ')', invalid: false }
}

/** Shared option resolution for both the modal FieldControl and the inline
 *  editor, so relation/static dropdowns stay identical in either surface. */
export function fieldSelectOptions(field: FieldDef, options: OptionLookup): { value: string | number; label: string }[] {
  if (field.staticOptions) {
    return field.staticOptions.map((option) => ({ value: option.value, label: option.label() }))
  }

  return field.source ? options(field.source).map((option) => ({ value: option.id, label: option.label })) : []
}

/** A select/multiselect cell value → the list of chip values to render. A single
 *  select is one chip; "none" (0 / '' / null) is no chips. */
export function chipValues(raw: unknown): (string | number)[] {
  if (Array.isArray(raw)) {
    return raw as (string | number)[]
  }
  if (raw === undefined || raw === null || raw === '' || raw === 0) {
    return []
  }

  return [raw as string | number]
}

/** Read-only chips for a select/multiselect column in display mode, so reference
 *  columns read as chips (visually distinct from free text) in both grids. */
export function ReadonlyChips(props: Readonly<{ values: (string | number)[]; options: { value: string | number; label: string }[] }>) {
  const labelOf = (value: string | number): string => props.options.find((option) => String(option.value) === String(value))?.label ?? String(value)

  return (
    <span class="inline-tags is-readonly">
      <For each={props.values}>
        {(value) => <span class="tag"><span class="tag-label">{labelOf(value)}</span></span>}
      </For>
    </span>
  )
}

/**
 * Compact in-cell editor for inline (spreadsheet-style) editing. It owns its
 * keys: Enter commits (direction from the user's preference), Tab/Shift+Tab
 * commit and move right/left, Escape cancels; all four stopPropagation so
 * neither the grid nor the global shortcut handler sees them. Blur commits in
 * place (click-away). The value is coerced back to the field's payload type on
 * commit, matching FieldControl.
 */
/** Text typed into an open editor, as its commit would read it right now. */
export type PendingValue = () => FormValues[string] | null

export function InlineEditor(props: {
  field: FieldDef
  label: string
  initial: FormValues[string]
  seed?: string
  /** Shown in the empty input. The grouped worklog has no column headings over
   *  its fields, so without it a blank editor says nothing about what belongs in
   *  it. Ignored for a date (which states its format instead). */
  placeholder?: string
  options: OptionLookup
  onCommit: (value: FormValues[string], direction?: CommitDirection) => void
  onCancel: () => void
  /** Told whether the typed value differs from the one the editor opened with,
   *  so the grid can ask before a reload drops it (#1096), and that text when the
   *  editor goes without a commit (gone, #1122). The value comes as a function:
   *  read when the grid takes the text over, it resolves a shorthand date
   *  against that day, as a commit would. A gone editor also hands over its raw
   *  text, for the editor that shows the same cell again. */
  onPendingChange?: (pending: boolean, value: PendingValue | null, gone?: boolean, raw?: string) => void
}) {
  const isCheckbox = (): boolean => props.field.type === 'checkbox'
  // Enhanced date cell (opt-in): calendar popover + type-the-day autocomplete.
  const isEnhancedDate = (): boolean => props.field.type === 'date' && props.field.enhancedDate === true
  const isNumber = (): boolean => props.field.type === 'number'
  // A number starts in the browser's notation ("1,125" under de), so the text
  // reads back as the stored value; "1.125" would read as 1125 there.
  const numberSeed = (): string => formatNumberInput(props.initial, undefined, props.field.unit)
  const [value, setValue] = createSignal<string | boolean>(isCheckbox() ? Boolean(props.initial) : isNumber() ? numberSeed() : String(props.initial ?? ''))
  const openedWith = untrack(value)
  createEffect(() => {
    const pending = value() !== openedWith
    props.onPendingChange?.(pending, pending ? coerced : null)
  })
  let control: HTMLInputElement | HTMLSelectElement | undefined
  // Stable id linking the date input to its visually-hidden format hint, so the
  // required YYYY-MM-DD format is announced (a placeholder alone is not reliable).
  const dateHintId = createUniqueId()
  // Calendar popover open state (enhanced date only).
  const [calOpen, setCalOpen] = createSignal(false)
  // "Now" for the calendar + autocomplete — the same source the grid uses, so a
  // frozen clock in tests is honoured.
  const today = (): string => isoDate(new Date())
  // Guards against a second commit: the keydown move already committed, and the
  // editor then unmounts and blurs — the blur must not re-commit.
  let done = false

  const [numberInvalid, setNumberInvalid] = createSignal(false)
  // The recognized value (or the error) under a number editor, while typing.
  const echoId = createUniqueId()
  const echo = createMemo(() => (isNumber() ? numberEcho(value() as string, props.field.unit) : null))

  function coerced(): FormValues[string] | null {
    if (isCheckbox()) {
      return value() as boolean
    }
    const raw = value() as string
    // Enhanced date: a value already in ISO shape commits verbatim; otherwise run
    // type-the-day completion ("7" → the 7th of today's month/year, "" → today).
    // A completion that isn't a real date falls through as the raw text so the
    // host's own validation flags it (no auto-save) rather than saving garbage.
    if (isEnhancedDate()) {
      return isRealIsoDate(raw) ? raw : (parseDateInput(raw, today(), ISO_PREF) ?? raw)
    }
    if (isNumber()) {
      // Read by the browser's locale, plus durations for hours; empty is 0. Not
      // a number: null, which finish() refuses to commit.
      return parseNumberField(raw, props.field.unit)
    }
    if (props.field.type === 'select' && props.field.stringValue !== true) {
      return Number(raw)
    }

    return raw
  }

  // Grey ghost of the completed date while typing a partial value (enhanced date
  // only) — shown only when the completion differs from what's typed, so a fully
  // typed date shows no redundant echo. Reads the value signal, so it re-renders
  // as the user types without disturbing the typed text. ISO-pinned to match the
  // cell's ISO value + placeholder (see ISO_PREF).
  const dateGhostText = createMemo(() => (isEnhancedDate() ? dateGhost(value() as string, today(), ISO_PREF) : ''))

  const finish = (direction?: CommitDirection) => {
    if (done) {
      return
    }
    const committed = coerced()
    if (committed === null) {
      // Not a number: Enter/Tab keep the editor open and say why; leaving the
      // cell (blur) drops the edit, so neither 0 nor NaN is saved.
      if (direction === undefined) {
        cancel()

        return
      }
      setNumberInvalid(true)
      if (control instanceof HTMLInputElement) {
        control.setCustomValidity(numberInvalidMessage(props.field.unit))
        control.reportValidity()
      }

      return
    }
    done = true
    props.onCommit(committed, direction)
  }
  const cancel = () => {
    if (done) {
      return
    }
    done = true
    props.onCancel()
  }

  const onKeyDown = (event: KeyboardEvent) => {
    if (event.key === 'Enter') {
      event.preventDefault()
      event.stopPropagation()
      // 'next' = Enter: the controller guides to the next required field on an
      // incomplete row, else falls back to the user's stay/down preference. Tab
      // below always advances, so the user keeps an explicit move key.
      finish('next')
    } else if (event.key === 'Tab') {
      event.preventDefault()
      event.stopPropagation()
      finish(event.shiftKey ? 'left' : 'right')
    } else if (event.key === 'Escape') {
      event.preventDefault()
      event.stopPropagation()
      // The input keeps focus while the calendar is open (autoFocus=false), so its
      // own keydown owns Escape: the first Escape closes ONLY the calendar (typed
      // text survives), a second Escape cancels the cell edit.
      if (isEnhancedDate() && calOpen()) {
        setCalOpen(false)

        return
      }
      cancel()
    }
  }

  // The editor can go without a blur: Firefox and WebKit fire none when its
  // row leaves the list or is rendered anew from a new row object (#1122).
  // Text typed so far is handed over as gone, for the grid to keep: the
  // resolved value for a row that left, the raw text for the editor that shows
  // the same cell again.
  onCleanup(() => {
    if (!done && value() !== openedWith) {
      const typed = coerced()
      const raw = value()
      props.onPendingChange?.(true, () => typed, true, typeof raw === 'string' ? raw : undefined)
    }
  })

  onMount(() => {
    if (props.seed !== undefined && control instanceof HTMLInputElement) {
      setValue(props.seed)
    }
    control?.focus()
  })

  return (
    <Switch>
      <Match when={isCheckbox()}>
        <input
          ref={(el) => { control = el }}
          type="checkbox"
          class="inline-editor inline-check"
          aria-label={props.label}
          checked={value() as boolean}
          onInput={(e) => setValue(e.currentTarget.checked)}
          onKeyDown={onKeyDown}
          onBlur={() => finish()}
        />
      </Match>
      <Match when={isEnhancedDate()}>
        {/* ISO text input (kept yyyy-mm-dd throughout, like the plain date cell)
            with a body-portalled calendar and type-the-day autocomplete layered
            on top. The trigger + calendar preventDefault their mousedown so a
            click never blurs the input (which would finish() + unmount the editor
            before the click resolves); autoFocus={false} keeps the input focused
            when the popover opens so the same race can't happen on open. */}
        {/* Variant-A editor (design #572): a distinct accent-bordered pill that
            breaks OUT of the narrow date column and overlays the neighbours
            (with a shadow), so the digits, the grey completion ghost and the
            calendar trigger all get room. It stays position:absolute, so the
            hidden .inline-ghost still holds the column width — no table reflow. */}
        <span class="inline-date-editor">
          <input
            ref={(el) => { control = el }}
            type="text"
            placeholder="YYYY-MM-DD"
            aria-describedby={dateHintId}
            class="inline-editor inline-date-input"
            aria-label={props.label}
            value={value() as string}
            onInput={(e) => setValue(e.currentTarget.value)}
            onKeyDown={onKeyDown}
            // Blur commits (click-away) — EXCEPT when focus moves into the calendar,
            // which is body-portalled: the calendar's Today link / arrow nav call
            // button.focus() programmatically, and committing a partial value there
            // would tear the editor down. Only a real focus-OUT commits.
            onBlur={(event) => {
              const next = (event.relatedTarget as HTMLElement | null) ?? (document.activeElement as HTMLElement | null)
              if (next?.closest('[data-date-popup]')) {
                return
              }
              finish()
            }}
          />
          <Show when={dateGhostText() !== ''}>
            <span class="inline-date-ghost" aria-hidden="true">{dateGhostText()}</span>
          </Show>
          <DatePopover
            open={calOpen()}
            onOpenChange={setCalOpen}
            triggerClass="inline-date-trigger"
            triggerTabIndex={-1}
            autoFocus={false}
          // The focused input owns Escape (first closes the calendar, a second
          // cancels), and closing must not restore focus to the trigger — either
          // would blur the input into a premature commit / cell cancel.
          closeOnEscape={false}
          restoreFocus={false}
          value={isRealIsoDate(value() as string) ? value() as string : ''}
          todayIso={today()}
          // Selecting a day fills the ISO value and commits through the same
          // guarded finish() as the keyboard path (the 'done' guard makes this a
          // single commit, never a double).
          onSelect={(iso) => { setValue(iso); setCalOpen(false); finish() }}
          />
        </span>
        <span id={dateHintId} class="visually-hidden">{m.tracking_date_format_hint()}</span>
      </Match>
      <Match when={true}>
        <input
          ref={(el) => { control = el }}
          // Dates use a text input with the ISO value, not type="date": a native
          // date control renders in the browser's locale (mm/dd/yyyy, dd.mm.yyyy),
          // which changes the format on edit. Text keeps it yyyy-mm-dd throughout.
          // Numbers too: type="number" refuses 7.2 (step 1) and a decimal comma.
          type="text"
          inputmode={isNumber() && props.field.unit !== 'hours' ? 'decimal' : undefined}
          aria-invalid={numberInvalid() ? 'true' : undefined}
          placeholder={props.field.type === 'date' ? 'YYYY-MM-DD' : isNumber() ? (props.placeholder ?? numberPlaceholder(props.field.unit)) : props.placeholder}
          aria-describedby={props.field.type === 'date' ? dateHintId : echo() !== null ? echoId : undefined}
          class="inline-editor"
          aria-label={props.label}
          value={value() as string}
          onInput={(e) => { setValue(e.currentTarget.value); setNumberInvalid(false); e.currentTarget.setCustomValidity('') }}
          onKeyDown={onKeyDown}
          onBlur={() => finish()}
        />
        <Show when={props.field.type === 'date'}>
          <span id={dateHintId} class="visually-hidden">{m.tracking_date_format_hint()}</span>
        </Show>
        <Show when={echo()}>
          {(shown) => <span id={echoId} class={shown().invalid ? 'inline-number-echo is-invalid' : 'inline-number-echo'} aria-hidden="true">{shown().text}</span>}
        </Show>
      </Match>
    </Switch>
  )
}

const idOf = (row: object): number => Number((row as { id?: unknown }).id)
// Draft values compare as they are sent (JSON), like the drafts themselves.
const sameValue = (a: unknown, b: unknown): boolean => JSON.stringify(a) === JSON.stringify(b)

export interface InlineGridEditConfig<R extends object> {
  /** Reactive list of the rows currently shown (keyed by a numeric `id`). */
  rows: Accessor<readonly R[]>
  /** The field backing a column key (drives the editor type), or undefined. */
  fieldFor: (colKey: string) => FieldDef | undefined
  /** Whether a column can be edited in place (vs modal-only / read-only). */
  isInlineEditable: (colKey: string) => boolean
  /** The edit targets a cell holds, in the order it shows them. A composite cell
   *  (the worklog's grouped view puts customer, project and activity in one cell)
   *  answers with each field it renders; everything else answers with its own key,
   *  which is the default. Tab, Enter's guided fill and the activation path walk
   *  THESE, so a field that is not a column of its own is still reachable — and a
   *  cell that shows nothing on this row (a block continuation) answers with an
   *  empty list and is skipped. */
  cellFields?: (colKey: string, rowId: number) => string[]
  /** The order Tab and Enter's guided fill walk a row's fields in, when the layout
   *  is not it. A layout that regroups columns (the worklog's grouped view puts the
   *  time between the activity and the description) would otherwise dictate the
   *  keyboard order too; a field not listed keeps its place after the listed ones,
   *  in layout order. */
  fieldOrder?: readonly string[]
  /** Seed a fresh draft from a row (the editable form values). */
  seedDraft: (row: R) => FormValues
  /** Persist one row's draft (POST + refetch); rejects to surface a row error.
   *  May resolve with the row as the save's own response describes it. When its
   *  id differs (a new row's temp id → its server id, a holiday moved to another
   *  day) the controller follows the row there; taking it from the response, not
   *  from the refetched list, keeps that working when the refetch fails. */
  saveRow: (draft: FormValues, row: R) => Promise<R | void>
  /** Fallback for activating a non-inline column (e.g. open a modal); return
   *  true if it handled the activation. */
  onModalActivate?: (row: R) => boolean
  /** Called right after a cell commits, so the host can derive sibling draft
   *  fields (e.g. a ticket → project/customer mapping) through setDraftField. A
   *  Tab out of that cell steps over the fields it filled with a valid value. */
  onCommit?: (id: number, colKey: string, value: FormValues[string]) => void
  /** Called after a successful row save (e.g. a toast), with the row's id as
   *  `saveRow` resolved it (the persisted row's id), else the row's own id. Several
   *  rows can save at once, so a host that keeps per-save state keys it by id. */
  onSaved?: (rowId: number) => void
  /** Map a save error to a per-row message. Defaults to the generic load error. */
  saveErrorMessage?: (error: unknown) => string
  /** Name a row for the message shown when its save fails after the grid was
   *  left (#1096), e.g. an entry's date and times. Defaults to the row's id. */
  describeRow?: (draft: FormValues, row: R) => string
  /** The column keys whose draft value is missing/invalid (empty array = the row
   *  is complete and may auto-save). Drives the per-cell invalid hint and gates
   *  auto-save on completeness. Omit to disable auto-save (save on leave/force). */
  invalidFields?: (draft: FormValues, row: R) => string[]
  /** Whether a row has never been persisted (e.g. a brand-new work-log row with a
   *  temporary id). A new row's seed IS its content, so "draft equals seed" is not
   *  a no-op — it must still save once complete (see #495). Omit for grids that
   *  never create in-place new rows (the default: no row is treated as new). */
  isNewRow?: (row: R) => boolean
  /** The column to continue editing in after an Enter-triggered save persists a
   *  NEW row under a fresh id (saveRow resolved a row with a different id): the re-key
   *  unmounts the temp row, which would otherwise end the edit session and strand
   *  focus on <body> (#588). Omit to keep the edit session ending on save. */
  resumeColAfterCreate?: string
}

/**
 * The spreadsheet-style inline-edit controller shared by the admin grid and the
 * work-log grid. gridNav stays the single roving-tabindex/ARIA owner; this owns
 * per-row drafts (keyed by `id`) and saves the whole row once focus leaves it.
 * Create it inside a component (it registers reactive state + onCleanup).
 */
export function createInlineGridEdit<R extends object>(config: InlineGridEditConfig<R>) {
  const [editCell, setEditCell] = createSignal<{ rowId: number; colKey: string } | null>(null)
  const [drafts, setDrafts] = createStore<Record<number, FormValues>>({})
  const [savingRows, setSavingRows] = createStore<Record<number, boolean>>({})
  const [rowErrors, setRowErrors] = createStore<Record<number, string>>({})
  // Per-row list of missing/invalid column keys, for the quiet (border) hint
  // shown while auto-saving — never a blocking error message.
  const [fieldHints, setFieldHints] = createStore<Record<number, string[]>>({})
  let seedChar: string | undefined
  let moveHandle: GridMoveHandle | null = null
  let tableEl: HTMLElement | undefined
  let lastFocusedRowId: number | null = null
  // Select commits whose post-commit move has not run yet (see commitCell).
  let pendingMoves = 0
  // While the host's onCommit runs: the row it may fill sibling fields of, and the
  // fields it filled (see commitCell and setDraftField).
  let derivingRowId: number | null = null
  let derivedFields = new Set<string>()
  // Non-reactive snapshot of the row a draft was seeded from, so a pending edit
  // can still save on unmount even if the parent already cleared the rows list
  // (e.g. route/tab change) — rowById() would then return undefined.
  const originalRows = new Map<number, R>()
  // The saves of each row that succeeded, numbered in the order they were
  // sent, with the fields each changed against the seed its draft started from:
  // a save that settles late can tell which fields were saved after it was
  // sent. Kept only while a save is running; a save sent later has a higher
  // number than every one kept so far.
  let saveCount = 0
  const doneSaves = new Map<number, { order: number; changed: FormValues }[]>()
  // The seed each draft was taken from, as sent through JSON.stringify. A seed
  // can depend on the clock (the worklog suggests "now" as a new row's end), so
  // a fresh seed taken later is no measure of what the user changed (#1096).
  // A seed also changes after a save (see settleSavedRow) while the draft stays
  // as it is, so every change bumps seedsVersion for what reads rowDirty (the
  // leave-page guard, the unsaved cue and the Save button).
  const seeds = new Map<number, string>()
  const [seedsVersion, setSeedsVersion] = createSignal(0)
  const setSeed = (id: number, seed: string): void => {
    seeds.set(id, seed)
    setSeedsVersion((version) => version + 1)
  }
  const dropSeed = (id: number): void => {
    if (seeds.delete(id)) {
      setSeedsVersion((version) => version + 1)
    }
  }
  // The open editor holds typed text that has not reached the draft yet (it
  // commits on Enter, Tab or blur). A reload would drop it like a draft (#1096).
  const [pendingInput, setPendingInput] = createSignal(false)
  // That text as the editor would commit it, taken over if the grid goes while
  // the editor is still open (a shortcut or Back leaves with the focus in it).
  let pendingValue: PendingValue | null = null
  // The cell that text was typed into.
  let pendingCell: { rowId: number; colKey: string } | null = null
  // Rows whose next successful save should resume the edit session (#588). The
  // intent must stick to the ROW, not to one flushRow call: the Enter commit's
  // flush can find an earlier flush still in flight (e.g. a row-leave flush the
  // server rejects as incomplete) and bail on the savingRows guard — the save
  // that finally persists the row then runs from the follow-up refreshHints,
  // which doesn't carry the flag.
  const resumePending = new Set<number>()
  // Set when the grid unmounts. A save that fails after that has no row left to
  // show its error on, so it goes to the layout's notice instead (#1096).
  let disposed = false
  // Saves still running when the grid went, by row: each releases its hold on
  // the page once it has sent what changed meanwhile.
  const leaveHolds = new Map<number, () => void>()

  const rowById = (id: number): R | undefined => originalRows.get(id) ?? config.rows().find((row) => idOf(row) === id)

  // The row merged with its pending draft, so edited-but-unsaved cells render
  // current values without touching the query cache.
  const overlayRow = (row: R): R => {
    const draft = drafts[idOf(row)]

    return draft !== undefined ? { ...row, ...draft } as R : row
  }

  const isEditing = (id: number, colKey: string): boolean => {
    const cell = editCell()

    return cell !== null && cell.rowId === id && cell.colKey === colKey
  }

  const draftValue = (id: number, colKey: string): FormValues[string] | undefined => drafts[id]?.[colKey]

  // A draft is only "dirty" when it actually differs from the row it was seeded
  // from. Entering a cell seeds a draft (so the editor + overlay work), but that
  // alone is not a change — comparing against a fresh seed keeps the dirty cues
  // (warning tint, disk button) and the save off until the user really edits.
  const rowDirty = (id: number): boolean => {
    const draft = drafts[id]
    if (draft === undefined) {
      return false
    }
    const row = rowById(id)
    seedsVersion()
    return row !== undefined && JSON.stringify(draft) !== (seeds.get(id) ?? JSON.stringify(config.seedDraft(row)))
  }
  const isDirty = rowDirty

  // A never-persisted row whose draft is complete must still be saved even though
  // it equals its seed — the seed IS its content (e.g. a "Continue" row pre-filled
  // from another entry). Without this, such a row reads as a clean no-op and is
  // silently discarded instead of saved (#495). An incomplete new row is NOT
  // persisted here, so an abandoned blank row is dropped quietly rather than
  // raising a validation error.
  const isNewAndComplete = (id: number, row: R): boolean => {
    if (config.isNewRow?.(row) !== true) {
      return false
    }
    const draft = drafts[id]

    return draft !== undefined
      && (config.invalidFields === undefined || config.invalidFields(draft, row).length === 0)
  }

  // A row holding edits nothing has saved yet: the unmount save and the
  // leave-page guard below both go by this.
  const rowUnsaved = (id: number, row: R): boolean => rowDirty(id) || isNewAndComplete(id, row)
  const describeRow = (id: number, draft: FormValues, row: R): string => config.describeRow?.(draft, row) ?? `#${id}`
  const leaveFailureMessage = (label: string, caught: unknown): string =>
    m.grid_leave_not_saved({ entry: label, reason: config.saveErrorMessage?.(caught) ?? m.app_load_error() })
  // A new row the grid's own rules call incomplete is not posted when the grid
  // goes: the server would only reject it with its raw validation text. The
  // notice names the fields still missing, by the labels the grid shows.
  const missingOnLeave = (draft: FormValues, row: R): string[] =>
    config.isNewRow?.(row) === true ? (config.invalidFields?.(draft, row) ?? []) : []
  const incompleteMessage = (label: string, missing: string[]): string =>
    m.grid_leave_incomplete({
      entry: label,
      fields: new Intl.ListFormat(getLocale(), { type: 'conjunction' }).format(missing.map((key) => config.fieldFor(key)?.label() ?? key)),
    })
  const hasUnsavedRows = createMemo(() => Object.keys(drafts).some((key) => {
    const row = rowById(Number(key))

    return row !== undefined && rowUnsaved(Number(key), row)
  }))

  // A reload or a closed tab would drop an unsaved row without a word (#1096):
  // while one exists, the browser asks before the page goes. Only the browser's
  // own prompt is possible here (it ignores any text of ours), and no save is
  // tried, as the page may be gone before a request completes.
  createEffect(() => {
    // A running save counts too: an edit back to the value the row was opened
    // with matches its seed, but not what that save sends.
    if (!hasUnsavedRows() && !(editCell() !== null && pendingInput()) && !Object.values(savingRows).some(Boolean)) {
      return
    }
    const askBeforeLeaving = (event: BeforeUnloadEvent): void => {
      event.preventDefault()
    }
    window.addEventListener('beforeunload', askBeforeLeaving)
    onCleanup(() => window.removeEventListener('beforeunload', askBeforeLeaving))
  })

  // Drop a row's draft + field-hints + original-row snapshot — the teardown
  // shared by save-success, modal take-over, reset, and the clean-up of an
  // unchanged draft. (rowErrors is cleared separately, only where it applies.)
  // A dropped draft has nothing left to save, so a pending resume intent (#588)
  // dies with it — flushRow's success path consumes its own intent BEFORE this.
  function clearDraftState(id: number): void {
    setDrafts(produce((store) => { delete store[id] }))
    setFieldHints(produce((store) => { delete store[id] }))
    originalRows.delete(id)
    dropSeed(id)
    resumePending.delete(id)
  }

  // Drop a draft that ended up identical to its original row (opened a cell and
  // left without changing it, or edited a value back) so the row shows no dirty
  // state and never triggers a no-op save.
  function discardIfClean(id: number): void {
    // While a save of the row runs, a draft equal to the row as it was opened
    // still differs from what that save sends: keep it until the save is done
    // (settleSavedRow measures it against what was sent).
    if (drafts[id] !== undefined && !savingRows[id] && !rowDirty(id)) {
      clearDraftState(id)
    }
  }

  // An edit starts from the row as it is: seed its draft unless one is open.
  function seedDraftOnce(id: number, row: R): void {
    if (drafts[id] === undefined) {
      const seed = config.seedDraft(row)
      setDrafts(id, seed)
      setSeed(id, JSON.stringify(seed))
      originalRows.set(id, row)
    }
  }

  function beginEdit(id: number, colKey: string, char?: string): boolean {
    if (!config.isInlineEditable(colKey)) {
      return false
    }
    const row = rowById(id)
    if (row === undefined) {
      return false
    }
    // The cell is open already (e.g. a double-click inside its editor to select
    // a word): the editor stays, and so does what was typed into it.
    if (isEditing(id, colKey)) {
      return true
    }
    seedDraftOnce(id, row)
    setPendingInput(false)
    pendingValue = null
    pendingCell = null
    const field = config.fieldFor(colKey)
    // Only text-like fields are seeded with the keystroke that opened them.
    seedChar = char !== undefined && (field?.type === 'text' || field?.type === 'number' || field?.type === 'date') ? char : undefined
    setRowErrors(id, '')
    setEditCell({ rowId: id, colKey })

    return true
  }

  // gridNav offers the focused cell on Enter/F2/printable; open an editor and
  // return true so the grid suppresses its default "focus first control".
  const onActivate = (cell: HTMLTableCellElement, key: ActivateKey, initial?: string): boolean => {
    const id = Number(cell.getAttribute('data-row-id'))
    const colKey = cell.getAttribute('data-col-key')
    if (!id || colKey === null) {
      return false
    }
    // A composite cell opens the first field it shows, so Enter is never a dead end.
    const fields = fieldsOfCell(colKey, id)
    if (fields.length > 0) {
      return beginEdit(id, fields[0]!, key === 'type' ? initial : undefined)
    }
    // A modal-only column (multiselect / locked relation) opens the full editor
    // on Enter/F2 so it stays reachable from the keyboard.
    if (config.fieldFor(colKey) !== undefined && key !== 'type' && config.onModalActivate !== undefined) {
      const row = rowById(id)
      if (row !== undefined) {
        return config.onModalActivate(row)
      }
    }

    return false
  }

  // Tab / Shift+Tab from an editor: move horizontally to the next INLINE-EDITABLE
  // cell and open its editor — so Tab walks across the row staying in edit mode
  // (the classic-grid behaviour), skipping non-editable cells (duration, actions)
  // and stopping at the row edge. Reads document.activeElement because the grid's
  // move handle is the single writer of focus + the roving tabindex.
  // The editable fields a cell holds; see config.cellFields.
  const fieldsOfCell = (colKey: string, rowId: number): string[] => {
    const declared = config.cellFields?.(colKey, rowId)
    if (declared !== undefined) {
      return declared.filter((key) => config.isInlineEditable(key))
    }

    return config.isInlineEditable(colKey) ? [colKey] : []
  }

  // One flat sequence of (cell, field) pairs in a row's reading order, so a field
  // inside a composite cell takes its turn like any other.
  const editTargets = (rowId: number): { colKey: string; field: string }[] => {
    // A hidden column (the admin grids' "fit columns to width") takes no turn.
    const inLayoutOrder = Array.from(tableEl?.querySelectorAll<HTMLElement>(`td[data-row-id="${rowId}"][data-col-key]:not([data-col-hidden])`) ?? [])
      .flatMap((td) => {
        const colKey = td.dataset.colKey

        return colKey === undefined ? [] : fieldsOfCell(colKey, rowId).map((field) => ({ colKey, field }))
      })
    const order = config.fieldOrder
    if (order === undefined) {
      return inLayoutOrder
    }
    const rank = (field: string): number => {
      const at = order.indexOf(field)

      return at === -1 ? order.length : at
    }

    // Array#sort is stable, so unlisted fields keep their layout order.
    return inLayoutOrder.sort((a, b) => rank(a.field) - rank(b.field))
  }

  // Step from the open field to the next one in the ROW's own sequence of edit
  // targets rather than walking cells: a composite cell holds several fields, and
  // a select commits from a body-portalled popup, after which the roving cell is no
  // longer a reliable account of where the user was (picking a customer then
  // skipped the project beside it and landed in the next cell).
  // Returns false when the open field is not one of the row's declared targets.
  // `skip` names fields the step passes over: the ones the commit just filled in.
  function stepWithinRow(direction: 'left' | 'right', open: { rowId: number; colKey: string }, skip: ReadonlySet<string>): boolean {
    const targets = editTargets(open.rowId)
    const at = targets.findIndex((target) => target.field === open.colKey)
    if (at === -1) {
      return false
    }
    const step = direction === 'right' ? 1 : -1
    let next = at + step
    while (next >= 0 && next < targets.length && skip.has(targets[next]!.field)) {
      next += step
    }
    // Past the end: a row that has never been saved wraps to the other end of
    // itself (the worklog opens one on its ticket, in the middle of the sequence,
    // so fields lie behind it as well as ahead); any other row stops at the row
    // edge, as it always did.
    const wrapped = next < 0 || next >= targets.length
    if (wrapped) {
      const row = rowById(open.rowId)
      if (row === undefined || config.isNewRow?.(row) !== true) {
        return true // handled: the row edge is where Tab stops
      }
    }
    const target = wrapped
      ? (direction === 'right' ? targets[0] : targets.at(-1))
      : targets[next]
    if (target !== undefined && !(wrapped && target.field === open.colKey)) {
      moveHandle?.focusCell(open.rowId, target.colKey)
      beginEdit(open.rowId, target.field)
    }

    return true
  }

  function moveAndEdit(direction: 'left' | 'right', from?: { rowId: number; colKey: string }, skip: ReadonlySet<string> = new Set()): void {
    // The field Tab left: commitCell clears the edit state before it moves, so the
    // caller passes what was open — reading editCell() here would always see null.
    const open = from ?? editCell()
    if (open !== null && stepWithinRow(direction, open, skip)) {
      return
    }
    // The open field is not one of the row's declared targets (a host that declares
    // none, or a cell rendered outside the row): fall back to walking cells.
    const rovingCell = (): HTMLElement | null =>
      tableEl?.querySelector<HTMLElement>('td[tabindex="0"], th[tabindex="0"]') ?? null
    for (let i = 0; i < 30; i++) {
      const before = rovingCell()
      moveHandle?.move(direction)
      const cell = rovingCell()
      if (cell === null || cell === before) {
        return // clamped at the row edge — no editable cell that way
      }
      const colKey = cell.getAttribute('data-col-key')
      const id = Number(cell.getAttribute('data-row-id'))
      const fields = colKey === null ? [] : fieldsOfCell(colKey, id)
      // Entering a cell from the left opens its first field, from the right its last.
      const target = direction === 'right' ? fields[0] : fields.at(-1)
      if (id && target !== undefined) {
        beginEdit(id, target)

        return
      }
    }
  }

  // Enter on an INCOMPLETE row jumps to the next field that still needs input (a
  // required/invalid cell) and opens its editor — a guided fill flow. Forward-only
  // in the row's column order: it advances to the next required cell to the RIGHT of
  // the one just committed and never wraps back to an earlier cell (which would feel
  // like the cursor jumping backwards). Returns false when nothing required remains
  // to the right — Enter then follows the stay/down preference. A no-op when the
  // host provides no invalidFields.
  function moveToNextRequired(rowId: number, fromColKey: string): boolean {
    if (config.invalidFields === undefined || tableEl === undefined) {
      return false
    }
    const row = rowById(rowId)
    if (row === undefined) {
      return false
    }
    // A Tab out of an untouched field drops the row's draft again (it equalled its
    // seed), so read the row itself when there is none — otherwise the guided fill
    // silently stops exactly when it is most needed: on a fresh, empty row.
    const draft = drafts[rowId] ?? config.seedDraft(row)
    const invalid = new Set(config.invalidFields(draft, row))
    if (invalid.size === 0) {
      return false
    }
    const targets = editTargets(rowId)
    const from = targets.findIndex((target) => target.field === fromColKey)
    // Forward only, and never past the row's end: Enter guides, it does not cycle.
    // (Tab is what walks the whole row — see stepWithinRow. Wrapping here as well
    // opened an editor the caller had not asked for, which broke a flow that sets
    // the fields in its own order.)
    for (const target of targets.slice(from + 1)) {
      if (invalid.has(target.field)) {
        moveHandle?.focusCell(rowId, target.colKey)
        beginEdit(rowId, target.field)

        return true
      }
    }

    return false
  }

  function commitCell(value: FormValues[string], direction?: CommitDirection): void {
    const cell = editCell()
    if (cell === null) {
      return
    }
    // A flush may have dropped the clean draft while the editor stayed open
    // (e.g. the page was hidden): the commit starts a new one.
    const openRow = rowById(cell.rowId)
    if (openRow !== undefined) {
      seedDraftOnce(cell.rowId, openRow)
    }
    if (drafts[cell.rowId] === undefined) {
      setEditCell(null)

      return
    }
    setDrafts(cell.rowId, cell.colKey, value)
    // Let the host react to a commit (e.g. derive sibling fields from a ticket),
    // noting the sibling fields it fills in.
    derivingRowId = cell.rowId
    derivedFields = new Set()
    try {
      config.onCommit?.(cell.rowId, cell.colKey, value)
    } finally {
      derivingRowId = null
    }
    const derived = derivedFields
    derived.delete(cell.colKey)
    seedChar = undefined
    setEditCell(null)
    // If the net result equals the original row (no real change, or a value
    // edited back), drop the draft so the row stays clean — and refreshHints
    // then sees no draft and skips the (pointless) auto-save. A complete NEW row
    // is the exception: its seed IS its content, so dropping it here would discard
    // a pre-filled "Continue" entry instead of saving it (#495).
    const committedRow = rowById(cell.rowId)
    if (committedRow === undefined || !isNewAndComplete(cell.rowId, committedRow)) {
      discardIfClean(cell.rowId)
    }
    // A Tab move (left/right) stays in the same row and opens the next cell's
    // editor; auto-saving now would refetch and remount that editor away (#481),
    // so defer the save to row-leave. Every ENTER commit of a select or
    // multiselect (a pick in the open list, or ENTER on the closed list) does the
    // same (#1078): it takes the value and moves on, and the row saves when it is
    // left. Every other commit auto-saves as before. An Enter commit ('next') of a
    // text field keeps the user in the row, so a save it triggers may resume the
    // edit session after a new row is re-keyed (#588).
    const fromType = config.fieldFor(cell.colKey)?.type
    const fromSelect = fromType === 'select' || fromType === 'multiselect'
    const enterInSelect = direction === 'next' && fromSelect
    const staysInRowViaTab = direction === 'left' || direction === 'right'
    refreshHints(cell.rowId, !staysInRowViaTab && !enterInSelect, direction === 'next')
    // Tab steps over the fields this commit filled in with a valid value: a ticket
    // that maps to a project has just set the customer and project, so Tab goes on
    // to the first field the user still has to fill (#1076). A field the commit
    // cleared (a customer change resets the project) is invalid and keeps its turn.
    const filledIn = autofilledValid(cell.rowId, derived)

    // The post-commit move (all through the grid's setActive — the single
    // roving-tabindex writer). Enter (stay/down) on an incomplete row is guided to
    // the next required field; otherwise it follows the stay/down preference. Tab
    // walks to the next editable cell.
    const { rowId, colKey } = cell
    const advance = (): void => {
      if (direction === 'left' || direction === 'right') {
        moveAndEdit(direction, { rowId, colKey }, filledIn)

        return
      }
      // Enter ('next'): guide to the next required field on an incomplete row, else
      // fall back to the user's Enter (stay/down) preference. Click-select and the
      // plain stay/down directions keep their behaviour (no guide).
      const enter = direction === 'next'
      if (enter && moveToNextRequired(rowId, colKey)) {
        return
      }
      // A complete NEW row continued in the next field after the save Enter used
      // to trigger here (resumeColAfterCreate); without that save, ENTER in a
      // select walks on like Tab to get there (#1078).
      const row = rowById(rowId)
      if (enterInSelect && row !== undefined && config.isNewRow?.(row) === true) {
        moveAndEdit('right', { rowId, colKey })

        return
      }
      const effective = enter ? getEnterBehavior() : direction
      if (effective === 'down') {
        moveHandle?.move('down')
      } else if (effective === 'stay') {
        moveHandle?.focusActive()
      }
    }
    // A select/multiselect editor lives in a body-portal; Ark restores focus to its
    // (now-unmounting) trigger as it closes, which would steal focus to <body> and
    // lose the cell. Run the move AFTER that teardown so focus lands where we put it.
    if (fromSelect) {
      // Until the move has run, focus sits on <body> — the popup has closed and
      // nothing has taken its place. That is a hand-over, not the user leaving the
      // table, and reading it as one saves the row mid-walk (#771).
      pendingMoves += 1
      // Skip if the grid was torn down (route change) before the frame fires, so we
      // never drive focus into a stale/unmounted grid (moveHandle is nulled on dispose).
      requestAnimationFrame(() => {
        const alive = moveHandle !== null
        try {
          // An editor opened since the commit means the user has moved on within
          // this frame; moving now would take the focus out of that editor and
          // close it again.
          if (alive && editCell() === null) {
            advance()
          }
        } finally {
          pendingMoves -= 1
        }
        // A move that opened nothing (the row's edge) leaves focus outside the
        // table for real; the check that was held back runs now. Not after the
        // grid was torn down: unmounting already saved what it held, and this
        // would save the same draft a second time.
        if (alive) {
          queueMicrotask(flushIfFocusLeftTable)
        }
      })
    } else {
      advance()
    }
  }

  // After a commit: recompute the row's invalid-field hints and, when the row is
  // complete (no invalid fields), auto-save it quietly. Saving no longer depends
  // on leaving the row. A no-op when the host provides no invalidFields.
  //
  // autoSave is suppressed for a Tab move that keeps editing the SAME row: saveRow
  // refetches, which remounts the rows and would unmount the editor Tab just opened
  // on the next cell (#481 — "lose inline-edit mode on Tab"). The row still saves
  // when focus leaves it (onTableFocusOut / row-leave) or on any non-Tab commit.
  function refreshHints(id: number, autoSave = true, resumeEdit = false): void {
    if (config.invalidFields === undefined) {
      return
    }
    const draft = drafts[id]
    const row = rowById(id)
    if (draft === undefined || row === undefined) {
      return
    }
    const invalid = config.invalidFields(draft, row)
    setFieldHints(id, invalid)
    if (autoSave && invalid.length === 0) {
      void flushRow(id, resumeEdit)
    }
  }

  // The fields of `derived` that now hold a valid value on the row.
  function autofilledValid(id: number, derived: ReadonlySet<string>): ReadonlySet<string> {
    const row = rowById(id)
    if (derived.size === 0 || row === undefined) {
      return derived
    }
    const invalid = config.invalidFields?.(drafts[id] ?? config.seedDraft(row), row) ?? []

    return new Set([...derived].filter((field) => !invalid.includes(field)))
  }

  function cancelCell(): void {
    const id = editCell()?.rowId
    seedChar = undefined
    setEditCell(null)
    // Cancelling the current cell leaves the draft untouched; if that draft only
    // ever held the seeded (unchanged) values, drop it so the row stays clean.
    if (id !== undefined) {
      discardIfClean(id)
    }
    moveHandle?.focusActive()
  }

  // Take over a row's pending draft (e.g. a modal opening on the same row):
  // returns a copy and drops the inline draft + open editor.
  function takeDraft(id: number): FormValues | undefined {
    const draft = drafts[id]
    if (draft === undefined) {
      return undefined
    }
    if (editCell()?.rowId === id) {
      setEditCell(null)
    }
    clearDraftState(id)

    return { ...draft }
  }

  // Discard a row's entire unsaved state and restore it to its underlying (DB)
  // values: drop the draft + field hints + any blocking row error, and close an
  // open editor on THIS row. overlayRow then falls back to the original row, so
  // every cell re-renders to its saved value reactively — no refetch (nothing
  // changed server-side). Unlike takeDraft (which hands the draft to a modal and
  // leaves rowErrors), this is the "throw away my edits" path. savingRows is left
  // untouched: never reset a row mid-save (the caller gates the UI on it).
  function resetRow(id: number): void {
    if (editCell()?.rowId === id) {
      setEditCell(null)
    }
    clearDraftState(id)
    setRowErrors(produce((store) => { delete store[id] }))
    // Forget the row as last-focused — a reset that REMOVES the row (a new row
    // dropped by the host) would otherwise leave a row-leave flush pointed at a
    // gone id (harmless via the rowById guard, but avoid the dangling reference).
    if (lastFocusedRowId === id) {
      lastFocusedRowId = null
    }
    seedChar = undefined
  }

  // A NEW row that persists mid-session is re-keyed: the temp-id row unmounts and
  // the saved entry renders as a fresh row, which ends the edit session and drops
  // keyboard focus to <body> (#588 — "leaves inline edit mode after save"). When
  // the save came from an in-row Enter commit and the user hasn't moved elsewhere
  // while it was in flight, continue the session on the persisted row: focus it
  // and open the resume column's (description) editor.
  function resumeEditAfterRekey(oldId: number, newId: number): void {
    const col = config.resumeColAfterCreate
    if (col === undefined || moveHandle === null) {
      return
    }
    // The resume INTENT was established when the save was triggered (an Enter
    // commit inside the row). Re-checking the focused row here would misfire:
    // unmounting the temp row makes the grid re-anchor its cursor to a neighbour
    // row, which is indistinguishable from a user move. So only a user who
    // meanwhile started EDITING another row, or took focus OUT of the grid to
    // another control (click-away mid-save), blocks the resume — focus on
    // <body> (or still inside the table / an editor popup) is reclaimed. An
    // editor open on the persisted row blocks it too: the user opened it there
    // once the host showed the row, or on the temp row and the re-key moved it.
    const openCell = editCell()
    if ((openCell !== null && openCell.rowId !== oldId) || focusLeftGrid()) {
      return
    }
    lastFocusedRowId = newId
    moveHandle.focusCell(newId, col)
    beginEdit(newId, col)
  }

  // A row that was never persisted and is not bookable yet cannot be saved: the
  // server rejects it (422) and the user is told a save failed while they are
  // still filling the row in. Half-filling one is the normal state of a new row —
  // every focus move into a select's popup used to post it — so mark what is
  // still missing and keep the draft instead. Returns true when it parked the row.
  function parkIncompleteNewRow(id: number, row: R, draft: FormValues): boolean {
    if (config.invalidFields === undefined || config.isNewRow?.(row) !== true) {
      return false
    }
    const missing = config.invalidFields(draft, row)
    if (missing.length === 0) {
      return false
    }
    setFieldHints(id, missing)
    resumePending.delete(id)

    return true
  }

  // Focus on a control outside the grid: the user went on elsewhere. Focus on
  // <body> (where a removed editor leaves it), in the table or in an editor's
  // popup is not that.
  function focusLeftGrid(): boolean {
    const active = document.activeElement

    return active !== null && active !== document.body && tableEl?.contains(active) !== true && !inEditorPopup(active)
  }

  // Focus on a cell of a row other than the given ones: the user moved there.
  function focusOnOtherRow(...ids: number[]): boolean {
    const rowId = rowIdOf(document.activeElement)

    return rowId !== null && !ids.includes(rowId)
  }

  // Focus on a cell of the given row that does not hold the given field.
  function focusOnOtherCell(rowId: number, field: string): boolean {
    const cell = document.activeElement instanceof HTMLElement ? document.activeElement.closest<HTMLElement>('td[data-row-id]') : null
    const colKey = cell?.getAttribute('data-col-key')

    return rowIdOf(cell) === rowId && typeof colKey === 'string' && !fieldsOfCell(colKey, rowId).includes(field)
  }

  // Text still in the open editor goes into its draft, as the editor's blur
  // would commit it. The editor's input can be gone without that blur: the grid
  // unmounts, or the row it sat in leaves the list, which Chromium reports as a
  // blur and Firefox and WebKit do not (#1122).
  //
  // A number the editor cannot read is refused, as a commit refuses it; once
  // the grid is gone, the page the user went to names the field and the row.
  function takeOverPendingInput(): void {
    const open = editCell()
    const draft = open === null ? undefined : drafts[open.rowId]
    if (open === null || draft === undefined || pendingValue === null) {
      return
    }
    const value = pendingValue()
    if (value === null) {
      if (disposed) {
        reportInvalidNumber(open.rowId, open.colKey, draft)
      }

      return
    }
    setDrafts(open.rowId, open.colKey, value)
    config.onCommit?.(open.rowId, open.colKey, value)
    setPendingInput(false)
    pendingValue = null
    pendingCell = null
    // The editor that shows the row again starts from the draft, not from
    // the keystroke that opened the one before it.
    seedChar = undefined
  }

  // A save that re-keyed its row (a new row's temp id, or a holiday moved to
  // another day) leaves a draft edited during the save keyed to an id the grid no
  // longer shows. Move it to the persisted row the save answered with, and rebase
  // it there: a field still holding the value that was sent takes the persisted
  // row's value (its identity, e.g. the holiday's originalDay), a field edited
  // since keeps the edit. The row comes from the save, never from the refetched
  // list, which may have failed or filter the row out, unless a save of the
  // persisted row was sent after this one (see againstLaterSave). Returns the id
  // the draft lives under afterwards.
  function rekeyRetainedDraft(id: number, persistedRow: R, sent: FormValues, order: number): number {
    const persistedId = idOf(persistedRow)
    const draft = drafts[id]
    if (draft === undefined) {
      return id
    }
    const opened = drafts[persistedId] === undefined ? undefined : { ...drafts[persistedId] }
    const { edits, base } = againstLaterSave(draft, persistedRow, order)
    const moved = opened === undefined ? rebaseOnPersisted(edits, sent, base) : mergeIntoOpened(edits, sent, persistedRow, opened)
    clearDraftState(id)
    setRowErrors(produce((store) => { delete store[id] }))
    // The row first: the leave-page guard reads it when the draft appears, and
    // the map is not reactive, so a later insertion would go unseen.
    if (opened === undefined) {
      originalRows.set(persistedId, base)
    }
    setDrafts(persistedId, moved)
    const openCell = editCell()
    if (openCell !== null && openCell.rowId === id) {
      setEditCell({ rowId: persistedId, colKey: openCell.colKey })
    } else if (opened !== undefined) {
      reopenOnChangedValue(persistedId, opened, moved)
    }
    if (lastFocusedRowId === id) {
      lastFocusedRowId = persistedId
    }

    return persistedId
  }

  // The host lists a created row before its create settles (the worklog does,
  // then waits for its refetch), and the user can save that row meanwhile. When
  // such a save, sent after the create, already succeeded, a field it changed
  // keeps the value the listed row holds (that save's, or a later write outside
  // the grid such as the worklog's Prolong) over the edit made during the
  // create; fields it left alone (measured against the seed it started from,
  // the listed row, which can differ from the create's answer) keep that edit,
  // and the rest comes from the listed row too. Without a listed row the
  // saves' own values count. Without such a save the draft and the row the create answered with
  // stay as they are: the listed row can differ from the answer without a
  // newer write (the server leaves a description "0" out of its answer).
  function againstLaterSave(draft: FormValues, persistedRow: R, order: number): { edits: FormValues; base: R } {
    const persistedId = idOf(persistedRow)
    const later = (doneSaves.get(persistedId) ?? []).filter((save) => save.order > order)
    if (later.length === 0) {
      return { edits: draft, base: persistedRow }
    }
    const changed: FormValues = Object.assign({}, ...later.map((save) => save.changed))
    const listedRow = config.rows().find((row) => idOf(row) === persistedId)
    if (listedRow === undefined) {
      return { edits: { ...draft, ...changed }, base: persistedRow }
    }
    const listed = config.seedDraft(listedRow)
    const edits: FormValues = { ...draft }
    for (const [key, value] of Object.entries(changed)) {
      edits[key] = listed[key] ?? value
    }

    return { edits, base: listedRow }
  }

  // An editor open on the row shows the value it opened with: when the row's
  // draft now holds another value for that field, reopen the editor on it, or
  // its commit would put the old one back. Text typed into it is the later edit
  // and stays.
  function reopenOnChangedValue(rowId: number, shown: FormValues, now: FormValues): void {
    const open = editCell()
    if (open?.rowId === rowId && !pendingInput() && !sameValue(now[open.colKey], shown[open.colKey])) {
      setEditCell(null)
      beginEdit(rowId, open.colKey)
    }
  }

  // A save that re-keyed its row while an editor stayed open on it, nothing
  // changed: the editor moves to the persisted row, on a draft seeded from the
  // saved row (or the one the user opened there), so its commit updates that
  // row instead of posting the temp id again. Returns the persisted id.
  function followEditorToSaved(id: number, persistedRow: R): number {
    const persistedId = idOf(persistedRow)
    const colKey = editCell()?.colKey
    clearDraftState(id)
    setRowErrors(produce((store) => { delete store[id] }))
    if (drafts[persistedId] === undefined) {
      const seed = config.seedDraft(persistedRow)
      originalRows.set(persistedId, persistedRow)
      setDrafts(persistedId, seed)
      setSeed(persistedId, JSON.stringify(seed))
    }
    if (colKey !== undefined) {
      setEditCell({ rowId: persistedId, colKey })
    }
    if (lastFocusedRowId === id) {
      lastFocusedRowId = persistedId
    }

    return persistedId
  }

  // A draft kept past a save, on the row the save answered with: a field still
  // holding the value that was sent takes the persisted row's value (which can
  // come from another write of the app, or be the row's identity), a field edited
  // since keeps the edit.
  function rebaseOnPersisted(draft: FormValues, sent: FormValues, persistedRow: R): FormValues {
    const seed = config.seedDraft(persistedRow)
    const rebased: FormValues = { ...draft }
    for (const key of Object.keys(rebased)) {
      const seeded = seed[key]
      if (seeded !== undefined && sameValue(rebased[key], sent[key])) {
        rebased[key] = seeded
      }
    }

    return rebased
  }

  // The host can list the persisted row before the save is done, and the user
  // can open it meanwhile (#1117): the draft edited during the save then joins
  // the draft already open there, which keeps its own edits. A field edited
  // during the save (it differs from what was sent) is taken over where the
  // opened draft still holds the value it was opened with. A field edited on
  // both keeps the opened draft's value: the persisted row is listed only once
  // the save has answered, and the new row leaves the list in the same step, so
  // an edit there is the later one. Text typed into the editor open on a field
  // is later still: the editor keeps it (see reopenOnChangedValue) and its
  // commit replaces the value taken over, while Escape leaves that value in the
  // draft. The seed stays as the row was opened, so what was taken over
  // still reads as unsaved and is saved. Linked fields (a ticket and the project
  // it implies) are taken over one by one, like the others.
  function mergeIntoOpened(draft: FormValues, sent: FormValues, persistedRow: R, opened: FormValues): FormValues {
    const persistedId = idOf(persistedRow)
    const openedWith = JSON.parse(seeds.get(persistedId) ?? JSON.stringify(config.seedDraft(rowById(persistedId) ?? persistedRow))) as FormValues
    const merged: FormValues = { ...opened }
    for (const [key, value] of Object.entries(draft)) {
      if (!sameValue(value, sent[key]) && sameValue(opened[key], openedWith[key])) {
        merged[key] = value
      }
    }

    return merged
  }

  // An editor open on a re-keyed row goes with the row it sat in, without a
  // blur in Firefox and WebKit (#1122): what was typed there is an edit made
  // during the save. The editor follows the row only while the user has not
  // gone on to a control outside the grid, to a cell of another row or to
  // another cell of the persisted row, as the focus it takes on opening would
  // pull them back. Returns true when the user went on so: the edit is not
  // resumed on the row either.
  function takeOverRekeyedEditor(id: number, persistedId: number): boolean {
    const open = editCell()
    if (open?.rowId !== id) {
      return false
    }
    takeOverPendingInput()
    if (focusLeftGrid() || focusOnOtherRow(id, persistedId) || focusOnOtherCell(persistedId, open.colKey)) {
      setEditCell(null)

      return true
    }

    return false
  }

  // What a successful save settles, in order: consume the resume intent, drop the
  // draft unless it changed since it was sent (else follow a re-keyed row with
  // it), tell the owner, and — for a new row the server re-keyed — resume the
  // edit on the persisted id. Returns the id the row's draft lives under.
  function settleSavedRow(id: number, persisted: R | void, sent: FormValues, sentJson: string, save: { order: number; from: FormValues }): number {
    const { order } = save
    const persistedId = persisted === undefined ? id : idOf(persisted)
    // Consume the resume intent before clearDraftState drops it with the
    // draft; it may come from THIS call or from an earlier flush this save
    // superseded (see resumePending) — a successful save always consumes it.
    const resume = resumePending.delete(id)
    const rekeyed = persisted !== undefined && persistedId !== id
    const wentOn = rekeyed && takeOverRekeyedEditor(id, persistedId)
    const draftId = settleDraftOfSavedRow(id, persisted, sent, sentJson, rekeyed, order)
    const changed = Object.fromEntries(Object.entries(sent).filter(([key, value]) => !sameValue(value, save.from[key])))
    doneSaves.set(persistedId, [...(doneSaves.get(persistedId) ?? []), { order, changed }])
    // A draft kept under its id is saved next from the row this save answered
    // with (its version, #1118), not from the row as the edit opened it.
    if (persisted !== undefined && !rekeyed && drafts[id] !== undefined) {
      originalRows.set(id, persisted)
    }
    config.onSaved?.(persistedId)
    if (resume && persistedId !== id && !wentOn) {
      resumeEditAfterRekey(id, persistedId)
    }

    return draftId
  }

  // A save that answered without a row, its draft kept (an editor is open on
  // the row, or it was edited during the save). The listed row is all the grid
  // knows of what the server holds, and it can carry what another user stored
  // meanwhile; whether the host's refetch already holds this save is unknown. So
  // the draft keeps only the fields the user edited, over the listed row: those
  // that differ from the row as it was opened or from what was sent (an edit
  // back to the opening value still counts). The seed is what was sent, over the
  // listed row the same way, so an edit made during the save is still saved and
  // the next save cannot send stale siblings back.
  function keepEditsOverListedRow(id: number, sent: FormValues, sentJson: string): void {
    const opened = originalRows.get(id)
    const listed = config.rows().find((row) => idOf(row) === id)
    if (opened === undefined || listed === undefined) {
      setSeed(id, sentJson)

      return
    }
    const kept = { ...drafts[id] }
    const openedWith = config.seedDraft(opened)
    const overListed = (values: FormValues): FormValues => {
      const next = config.seedDraft(listed)
      for (const [key, value] of Object.entries(values)) {
        if (!sameValue(value, openedWith[key]) || !sameValue(value, sent[key])) {
          next[key] = value
        }
      }

      return next
    }
    const next = overListed(kept)
    originalRows.set(id, listed)
    setDrafts(id, next)
    setSeed(id, JSON.stringify(overListed(sent)))
    reopenOnChangedValue(id, kept, next)
  }

  // The draft of a row a save succeeded for: dropped when nothing changed since
  // it was sent and no editor is open on the row, else kept and measured
  // against what was saved. Returns the id it lives under.
  function settleDraftOfSavedRow(id: number, persisted: R | void, sent: FormValues, sentJson: string, rekeyed: boolean, order: number): number {
    // Refetch has the saved values now, so dropping the draft shows no flash —
    // but only when nothing changed since (else the newer edits would be lost).
    let draftId = id
    const unchanged = drafts[id] !== undefined && JSON.stringify({ ...drafts[id] }) === sentJson
    // An editor still open on the row commits into its draft: keep the draft,
    // measured against what was saved, and on a re-keyed row move it with the
    // editor to the persisted id, so the commit never posts the temp id again.
    const editorOpen = editCell()?.rowId === id
    if (unchanged && !editorOpen) {
      clearDraftState(id)
    } else if (unchanged && persisted !== undefined && rekeyed) {
      draftId = followEditorToSaved(id, persisted)
    } else if (drafts[id] !== undefined && persisted === undefined) {
      keepEditsOverListedRow(id, sent, sentJson)
    } else if (rekeyed && persisted !== undefined) {
      draftId = rekeyRetainedDraft(id, persisted, sent, order)
    } else if (drafts[id] !== undefined && persisted !== undefined) {
      // The same against the row the save answered with, which can hold values
      // another write of the app stored meanwhile (Prolong's end): the edit, or the
      // unchanged draft of an editor left open, takes them for the fields it did
      // not change, or its follow-up would send the old values back. The follow-up starts from that row (its version, #1118),
      // not from the row as the edit opened it.
      const kept = { ...drafts[id] }
      const rebased = rebaseOnPersisted(kept, sent, persisted)
      setDrafts(id, rebased)
      setSeed(id, JSON.stringify(rebaseOnPersisted(sent, sent, persisted)))
      reopenOnChangedValue(id, kept, rebased)
    }

    return draftId
  }

  const stillUnsaved = (id: number): boolean => {
    const row = rowById(id)

    return row !== undefined && drafts[id] !== undefined && rowUnsaved(id, row)
  }

  // Keep the draft so edits aren't lost, and surface the failure. Auto-save
  // fires only once a row is complete (no invalid fields), so a rejection
  // here is a genuine server error (overlap, inactive project) with no field
  // hint to explain it — staying silent would hide a real failure.
  function showFailedSave(id: number, label: string, caught: unknown, resumeEdit: boolean, sentJson: string): void {
    // Cancel an intent THIS call carried: its Enter-save failed, so a later
    // unrelated flush that succeeds must not fire it and pull focus into this
    // row's description editor. An intent parked by a SWALLOWED Enter-flush
    // (savingRows guard) survives an unrelated save's failure on purpose —
    // the immediate follow-up flush consumes it (in-flight resume test).
    if (resumeEdit) {
      resumePending.delete(id)
    }
    setRowErrors(id, config.saveErrorMessage?.(caught) ?? m.app_load_error())
    // The grid was left while this save ran (a click on a nav link moves the
    // focus out of the table first, which starts it): the row error above
    // went with the page. A row edited back to what the server holds meanwhile
    // lost nothing, so the page the user went to shows nothing for it.
    // A row changed during the save is sent again by the follow-up below,
    // which reports its own result; this one would be wrong if that succeeds.
    if (disposed && stillUnsaved(id) && !changedSince(id, sentJson)) {
      reportGridLeaveFailure(leaveFailureMessage(label, caught))
    }
  }

  // A save without an answer (no response, or a 5xx after the commit) may have
  // committed: the server can hold what it sent. An edit made during it is then
  // measured against that, as after a successful save, so one back to the value
  // the row was opened with is still sent. A save refused with a reason left the
  // stored row as it was and keeps the opened row as the comparison.
  function takeSentAsStoredWhenUnknown(id: number, caught: unknown, sent: FormValues, sentJson: string): void {
    const status = (caught as { status?: unknown } | null)?.status
    const answerLost = caught instanceof TypeError || (typeof status === 'number' && status >= 500)
    const row = rowById(id)
    if (!answerLost || row === undefined || !changedSince(id, sentJson)) {
      return
    }
    setSeed(id, sentJson)
    originalRows.set(id, { ...row, ...sent })
  }

  // The row's draft differs from what a save of it sent: it was edited since.
  const changedSince = (id: number, sentJson: string): boolean =>
    drafts[id] !== undefined && JSON.stringify({ ...drafts[id] }) !== sentJson

  async function flushRow(id: number, resumeEdit = false): Promise<void> {
    const draft = drafts[id]
    const row = rowById(id)
    if (resumeEdit && draft !== undefined) {
      resumePending.add(id)
    }
    // After the unmount, the unmount save below owns every row: a late commit
    // (the editor's blur as it is removed) must not post the row a second time.
    if (disposed || draft === undefined || row === undefined || savingRows[id]) {
      return
    }
    // Nothing changed vs a fresh seed. For an EXISTING row that's a no-op — drop
    // the draft instead of re-POSTing an identical row. A complete NEW row is the
    // exception: its seed is its content, so it still needs persisting (#495).
    if (!rowDirty(id) && !isNewAndComplete(id, row)) {
      discardIfClean(id)
      resumePending.delete(id)

      return
    }
    if (parkIncompleteNewRow(id, row, draft)) {
      return
    }
    setSavingRows(id, true)
    setRowErrors(id, '')
    // Snapshot what we send: an edit committed WHILE this save is in flight (the
    // savingRows guard blocks a concurrent flush) lands in the live draft, so we
    // must not clear those newer edits on success — compare before dropping.
    const snapshot = { ...draft }
    const sentJson = JSON.stringify(snapshot)
    const label = describeRow(id, snapshot, row)
    const order = ++saveCount
    const from = JSON.parse(seeds.get(id) ?? JSON.stringify(config.seedDraft(row))) as FormValues
    let draftId = id
    let saved = false
    try {
      draftId = settleSavedRow(id, await config.saveRow(snapshot, row), snapshot, sentJson, { order, from })
      saved = true
    } catch (caught) {
      takeSentAsStoredWhenUnknown(id, caught, snapshot, sentJson)
      showFailedSave(id, label, caught, resumeEdit, sentJson)
    } finally {
      setSavingRows(id, false)
      if (!Object.values(savingRows).some(Boolean)) {
        doneSaves.clear()
      }
    }
    // Edits arrived during the save (draft kept + changed) → persist the newer
    // state (recomputes hints; auto-saves again only if still complete). The
    // grid may be gone by now: the unmount skipped this row as saving, so the
    // newer state goes the way the unmount would have sent it.
    // A saved draft compares with the seed the save left it (what the server
    // holds now, which can differ from what was sent); a draft re-keyed to the
    // persisted row with what that row was seeded with there. A failed save
    // compares with what was sent.
    const settledAs = saved ? seeds.get(draftId) ?? sentJson : sentJson
    if (changedSince(draftId, settledAs)) {
      if (disposed) {
        saveOnLeave(draftId)
      } else {
        refreshHints(draftId)
      }
    }
    leaveHolds.get(id)?.()
  }

  // Row-leave detection: when focus moves to a cell in a different row, save the
  // row we left (if dirty). focusin alone is robust — an editor closing and the
  // grid re-focusing the next cell both surface here.
  function rowIdOf(node: EventTarget | null): number | null {
    const cell = node instanceof HTMLElement ? node.closest<HTMLElement>('td[data-row-id]') : null

    return cell ? Number(cell.getAttribute('data-row-id')) : null
  }

  // A ChipSelect editor (data-chipselect-popup) and the enhanced date editor's
  // calendar (data-date-popup) both body-portal their popup outside the table;
  // focus inside either must read as "still editing the row", not "left the table".
  const inEditorPopup = (node: EventTarget | null): boolean =>
    node instanceof HTMLElement && node.closest('[data-chipselect-popup], [data-date-popup]') !== null

  function onTableFocusIn(event: FocusEvent): void {
    if (inEditorPopup(event.target)) {
      return // focusing the portalled popup doesn't leave the current row
    }
    const id = rowIdOf(event.target)
    if (id === lastFocusedRowId) {
      return
    }
    if (lastFocusedRowId !== null) {
      void flushRow(lastFocusedRowId)
    }
    lastFocusedRowId = id
  }

  function flushIfFocusLeftTable(): void {
    if (pendingMoves > 0) {
      return // a select's post-commit move is still to run; focus is in transit
    }
    const active = document.activeElement
    if (tableEl === undefined || (active !== null && (tableEl.contains(active) || inEditorPopup(active)))) {
      return
    }
    if (lastFocusedRowId !== null) {
      void flushRow(lastFocusedRowId)
    }
  }

  // Deferred so an editor unmounting + the grid re-focusing the next cell (all
  // synchronous) doesn't read as "left the table".
  function onTableFocusOut(): void {
    queueMicrotask(flushIfFocusLeftTable)
  }

  // Send a row's unsaved state once the grid is gone. The row is gone with it,
  // so an incomplete new row or a failed save is shown on the page the user
  // went to (#1096).
  function saveOnLeave(id: number): void {
    const row = rowById(id)
    if (row === undefined || drafts[id] === undefined || !rowUnsaved(id, row)) {
      return
    }
    const snapshot = { ...drafts[id] }
    const label = describeRow(id, snapshot, row)
    const missing = missingOnLeave(snapshot, row)
    if (missing.length > 0) {
      reportGridLeaveFailure(incompleteMessage(label, missing))

      return
    }
    // A reload before the request settles would cut it off unseen: the page
    // holds the prompt until then.
    const release = holdGridLeave()
    void config.saveRow(snapshot, row).catch((caught: unknown) => {
      reportGridLeaveFailure(leaveFailureMessage(label, caught))
    }).finally(release)
  }

  function reportInvalidNumber(id: number, colKey: string, draft: FormValues): void {
    const row = rowById(id)
    if (row !== undefined) {
      reportGridLeaveFailure(m.grid_leave_invalid_number({
        entry: describeRow(id, { ...draft }, row),
        field: config.fieldFor(colKey)?.label() ?? colKey,
      }))
    }
  }

  // Unmount / navigation away must not silently drop a pending edit.
  onCleanup(() => {
    disposed = true
    takeOverPendingInput()
    for (const key of Object.keys(drafts)) {
      // A row whose save is still running is sent by that save's follow-up
      // once it is done (flushRow), if it changed meanwhile.
      // Until then a reload would drop it unsent, and the grid's own prompt is
      // gone with the grid: the page holds the prompt.
      if (savingRows[Number(key)]) {
        leaveHolds.set(Number(key), holdGridLeave())
      } else {
        saveOnLeave(Number(key))
      }
    }
  })

  return {
    editCell,
    drafts,
    savingRows,
    rowErrors,
    fieldHints,
    /** True when the row has a missing/invalid draft value for this column. */
    fieldInvalid: (id: number, colKey: string): boolean => (fieldHints[id]?.includes(colKey) ?? false),
    seedChar: (): string | undefined => seedChar,
    overlayRow,
    /** The row a draft was opened from, else the row itself: a save of the
     *  draft names its version (#1118), not that of a newer refetched row. */
    editedFrom: (row: R): R => originalRows.get(idOf(row)) ?? row,
    isEditing,
    isDirty,
    draftValue,
    beginEdit,
    onActivate,
    commitCell,
    cancelCell,
    takeDraft,
    resetRow,
    flushRow,
    // Set a sibling field on an existing draft (e.g. after a ticket→project map).
    // Called from onCommit, the field counts as filled in by that commit only when
    // the call changes it: an unchanged ticket re-derives the values the row holds.
    setDraftField: (id: number, colKey: string, value: FormValues[string]): void => {
      const draft = drafts[id]
      if (draft !== undefined) {
        const changed = JSON.stringify(draft[colKey]) !== JSON.stringify(value)
        setDrafts(id, colKey, value)
        if (derivingRowId === id && changed) {
          derivedFields.add(colKey)
        }
      }
    },
    /** The open editor reports whether its text differs from the value it opened
     *  with (InlineEditor's onPendingChange), and that text when it goes without
     *  a commit, while its cell is still the open one (an editor the grid opened
     *  elsewhere meanwhile replaced it). A row rendered anew from a new row
     *  object shows the cell again: the text goes on in the editor there as
     *  typed, uncommitted, so the host does not normalise it under the user's
     *  next keystrokes and Escape still drops it. A row that left the list (a
     *  created row re-keyed) keeps the text in its draft. */
    notePendingInput: (pending: boolean, value: PendingValue | FormValues[string] | null = null, gone = false, raw?: string): void => {
      const read: PendingValue | null = pending ? (typeof value === 'function' ? value : () => value) : null
      if (gone) {
        const open = editCell()
        if (open !== null && open.rowId === pendingCell?.rowId && open.colKey === pendingCell.colKey) {
          if (raw !== undefined && config.rows().some((row) => idOf(row) === open.rowId)) {
            seedChar = raw
            pendingCell = null // the editor shown again reports the text anew
          } else {
            pendingValue = read
            takeOverPendingInput()
          }
        }

        return
      }
      // Text the user took back to the opening value is not shown again either.
      const open = editCell()
      if (!pending && open !== null && open.rowId === pendingCell?.rowId && open.colKey === pendingCell.colKey) {
        seedChar = undefined
      }
      setPendingInput(pending)
      pendingValue = read
      pendingCell = pending ? open : null
    },
    setMoveHandle: (handle: GridMoveHandle | null): void => { moveHandle = handle },
    setTableEl: (el: HTMLElement | undefined): void => { tableEl = el },
    onTableFocusIn,
    onTableFocusOut,
  }
}
