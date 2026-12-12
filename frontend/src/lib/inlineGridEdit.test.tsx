/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { fireEvent, render } from '@solidjs/testing-library'
import { createEffect, createMemo, createRoot, createSignal, For, Show, untrack } from 'solid-js'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import type { FieldDef, FormValues } from '../admin/types'
import { m } from '../paraglide/messages.js'
import { dismissGridLeaveNotices, gridLeaveNotices } from './gridLeaveNotice'
import { createInlineGridEdit, InlineEditor, type InlineGridEditConfig } from './inlineGridEdit'

interface Row {
  id: number
  name: string
}

/** One macrotask: every promise chain a resolved save starts has run by then. */
const settle = (): Promise<void> => new Promise((resolve) => { setTimeout(resolve, 0) })

/** What the browser reads: a cancelled beforeunload makes it ask before leaving. */
const unloadAsks = (): boolean => {
  const event = new Event('beforeunload', { cancelable: true })
  window.dispatchEvent(event)

  return event.defaultPrevented
}

/** What an editor shows is read when it opens: the value a host mounts it with. */
function watchOpenedValues<R extends object>(edit: ReturnType<typeof createInlineGridEdit<R>>): { opened: unknown[]; stop: () => void } {
  const opened: unknown[] = []
  const stop = createRoot((dispose) => {
    createEffect(() => {
      const cell = edit.editCell()
      if (cell !== null) {
        opened.push(untrack(() => edit.draftValue(cell.rowId, cell.colKey)))
      }
    })

    return dispose
  })

  return { opened, stop }
}

/** The controller needs a reactive owner; tests run it inside a throwaway root. */
function withController<T>(
  overrides: Partial<InlineGridEditConfig<Row>>,
  body: (edit: ReturnType<typeof createInlineGridEdit<Row>>) => Promise<T>,
): Promise<T> {
  return createRoot(async (dispose) => {
    try {
      const edit = createInlineGridEdit<Row>({
        rows: () => [{ id: 1, name: 'a' }],
        fieldFor: () => ({ name: 'name', label: () => 'Name', type: 'text' }),
        isInlineEditable: () => true,
        seedDraft: (row) => ({ name: row.name }),
        saveRow: () => Promise.resolve(),
        ...overrides,
      })

      return await body(edit)
    } finally {
      dispose()
    }
  })
}

describe('createInlineGridEdit flushRow', () => {
  it('saves the changed draft, then drops it and its hints and reports the save', async () => {
    const saveRow = vi.fn(() => Promise.resolve())
    const onSaved = vi.fn()
    await withController({ saveRow, onSaved }, async (edit) => {
      edit.beginEdit(1, 'name')
      edit.setDraftField(1, 'name', 'b')
      edit.cancelCell() // a save starts once the editor is closed (blur, row leave, Save button)
      await edit.flushRow(1)

      expect(saveRow).toHaveBeenCalledWith({ name: 'b' }, { id: 1, name: 'a' })
      expect(onSaved).toHaveBeenCalledTimes(1)
      expect(edit.drafts[1]).toBeUndefined()
      expect(edit.fieldHints[1]).toBeUndefined()
      expect(edit.savingRows[1]).toBe(false)
      expect(edit.rowErrors[1]).toBe('')
    })
  })

  it('keeps the draft when it changed while the save was in flight, and re-derives its hints', async () => {
    let release: () => void = () => undefined
    // Only the first save is held open: the unmount sends the newer edit too,
    // and the page asks until that request is done.
    const saveRow = vi.fn()
      .mockImplementationOnce(() => new Promise<void>((resolve) => { release = resolve }))
      .mockResolvedValue(undefined)
    const onSaved = vi.fn()
    const invalidFields = vi.fn((draft: FormValues) => (draft.name === 'c' ? ['name'] : []))
    await withController({ saveRow, onSaved, invalidFields }, async (edit) => {
      edit.beginEdit(1, 'name')
      edit.setDraftField(1, 'name', 'b')
      const flushing = edit.flushRow(1)
      edit.setDraftField(1, 'name', 'c') // edited while the POST is out
      release()
      await flushing

      expect(onSaved).toHaveBeenCalledTimes(1)
      expect(edit.drafts[1]).toEqual({ name: 'c' }) // newer edit survives
      expect(edit.fieldHints[1]).toEqual(['name']) // hints recomputed for it
    })
  })

  it('surfaces a rejected save as a row error and keeps the draft without reporting a save', async () => {
    const saveRow = vi.fn(() => Promise.reject(new Error('boom')))
    const onSaved = vi.fn()
    await withController({ saveRow, onSaved, saveErrorMessage: (e) => `failed: ${(e as Error).message}` }, async (edit) => {
      edit.beginEdit(1, 'name')
      edit.setDraftField(1, 'name', 'b')
      await edit.flushRow(1)

      expect(onSaved).not.toHaveBeenCalled()
      expect(edit.rowErrors[1]).toBe('failed: boom')
      expect(edit.drafts[1]).toEqual({ name: 'b' })
      expect(edit.savingRows[1]).toBe(false)
    })
  })

  it('parks a half-filled NEW row with field hints instead of posting it', async () => {
    const saveRow = vi.fn(() => Promise.resolve())
    await withController({
      saveRow,
      isNewRow: () => true,
      invalidFields: (draft) => (draft.name === '' ? ['name'] : []),
    }, async (edit) => {
      edit.beginEdit(1, 'name')
      edit.setDraftField(1, 'name', '')
      await edit.flushRow(1)

      expect(saveRow).not.toHaveBeenCalled()
      expect(edit.fieldHints[1]).toEqual(['name'])
      expect(edit.drafts[1]).toEqual({ name: '' })
      expect(edit.rowErrors[1]).toBe('')
    })
  })

  it('does not park an EXISTING row that misses a field (the server decides), and saves a complete new row', async () => {
    const saveRow = vi.fn(() => Promise.resolve())
    await withController({
      saveRow,
      isNewRow: () => false,
      invalidFields: () => ['name'],
    }, async (edit) => {
      edit.beginEdit(1, 'name')
      edit.setDraftField(1, 'name', 'b')
      await edit.flushRow(1)
      expect(saveRow).toHaveBeenCalledTimes(1)
    })

    const saveNew = vi.fn(() => Promise.resolve())
    await withController({
      saveRow: saveNew,
      isNewRow: () => true,
      invalidFields: () => [],
    }, async (edit) => {
      edit.beginEdit(1, 'name') // untouched draft == seed, but a complete NEW row still saves (#495)
      await edit.flushRow(1)
      expect(saveNew).toHaveBeenCalledTimes(1)
    })
  })

  it.each([
    ['the refetch lists the persisted row', true],
    ['the refetch fails and the list still shows the temp row', false],
  ])('moves a draft edited during a re-keying save to the persisted row and rebases it there when %s', async (_case, refetched) => {
    // A new row (temp id -1) whose create persists it as id 7, and the save answers
    // with row 7. A field edited while the create was out must re-save as an update
    // of row 7, with the fields it did not touch taken from row 7 as the save
    // answered it, whether or not the refetched list shows row 7.
    interface KeyedRow { id: number; name: string; note: string }
    const persisted: KeyedRow = { id: 7, name: 'a', note: 'server' }
    const [rows, setRows] = createSignal<KeyedRow[]>([{ id: -1, name: 'a', note: '' }])
    let release: () => void = () => undefined
    const saveRow = vi.fn()
      .mockImplementationOnce(() => new Promise<KeyedRow>((resolve) => {
        release = () => {
          if (refetched) {
            setRows([persisted])
          }
          resolve(persisted)
        }
      }))
      .mockResolvedValue({ ...persisted, name: 'b' })
    await createRoot(async (dispose) => {
      try {
        const edit = createInlineGridEdit<KeyedRow>({
          rows,
          fieldFor: () => ({ key: 'name', type: 'text' }) as never,
          isInlineEditable: () => true,
          seedDraft: (row) => ({ name: row.name, note: row.note }),
          saveRow,
          isNewRow: (row) => row.id < 0,
          invalidFields: () => [],
        })
        edit.beginEdit(-1, 'name')
        const flushing = edit.flushRow(-1)
        edit.setDraftField(-1, 'name', 'b') // edited while the create is out
        release()
        await flushing
        await Promise.resolve()

        expect(saveRow).toHaveBeenCalledTimes(2)
        expect(saveRow).toHaveBeenLastCalledWith({ name: 'b', note: 'server' }, { id: 7, name: 'a', note: 'server' })
        expect(edit.drafts[-1]).toBeUndefined()
        // The editor still open on the temp row follows it to the persisted row.
        expect(edit.isEditing(7, 'name')).toBe(true)
      } finally {
        dispose()
      }
    })
  })

  it('keeps an editor the user opened on the persisted row before a resumed save settles', async () => {
    // A new row (temp id -1) persists as id 7, and the host shows row 7 before
    // the save resolves (the work log publishes it, then refreshes its totals).
    // An editor the user opens on row 7 meanwhile must not be replaced by the
    // resume column's editor.
    interface KeyedRow { id: number; name: string; note: string }
    const [rows, setRows] = createSignal<KeyedRow[]>([{ id: -1, name: 'a', note: '' }])
    let release: () => void = () => undefined
    const saveRow = vi.fn(() => new Promise<KeyedRow>((resolve) => { release = () => resolve({ id: 7, name: 'a', note: '' }) }))
    const focusCell = vi.fn()
    await createRoot(async (dispose) => {
      try {
        const edit = createInlineGridEdit<KeyedRow>({
          rows,
          fieldFor: () => ({ key: 'name', type: 'text' }) as never,
          isInlineEditable: () => true,
          seedDraft: (row) => ({ name: row.name, note: row.note }),
          saveRow,
          isNewRow: (row) => row.id < 0,
          invalidFields: () => [],
          resumeColAfterCreate: 'name',
        })
        edit.setMoveHandle({ move: vi.fn(), focusActive: vi.fn(), focusCell })
        edit.beginEdit(-1, 'name')
        const flushing = edit.flushRow(-1, true) // an in-row Enter commit
        setRows([{ id: 7, name: 'a', note: '' }]) // the host shows the persisted row
        edit.beginEdit(7, 'note') // the user opens another editor on it
        release()
        await flushing

        expect(edit.isEditing(7, 'note')).toBe(true)
        expect(focusCell).not.toHaveBeenCalled()
      } finally {
        dispose()
      }
    })
  })

  // An editor open on the new row goes when the user moved to a cell of another
  // row during the create (#1122); the edit resumed after the create must not
  // pull the focus back from that cell either.
  it('does not resume the edit on the created row when the user moved to a cell of another row during the create', async () => {
    const table = document.createElement('table')
    const other = table.createTBody().insertRow().insertCell()
    other.dataset.rowId = '3'
    other.tabIndex = 0
    document.body.append(table)
    let release: () => void = () => undefined
    const saveRow = vi.fn(() => new Promise<Row>((resolve) => { release = () => resolve({ id: 7, name: 'a' }) }))
    const focusCell = vi.fn()
    try {
      await withController({ rows: () => [{ id: -1, name: 'a' }], saveRow, isNewRow: (row) => row.id < 0, invalidFields: () => [], resumeColAfterCreate: 'name' }, async (edit) => {
        edit.setMoveHandle({ move: vi.fn(), focusActive: vi.fn(), focusCell })
        edit.setTableEl(table)
        edit.beginEdit(-1, 'name')
        const flushing = edit.flushRow(-1, true) // an in-row Enter commit
        other.focus() // the user clicks a cell of another row
        release()
        await flushing

        expect(focusCell).not.toHaveBeenCalled()
        expect(edit.editCell()).toBeNull()
      })
    } finally {
      table.remove()
    }
  })

  it('drops an untouched draft of an existing row without posting', async () => {
    const saveRow = vi.fn(() => Promise.resolve())
    await withController({ saveRow }, async (edit) => {
      edit.beginEdit(1, 'name')
      await edit.flushRow(1)

      expect(saveRow).not.toHaveBeenCalled()
      expect(edit.drafts[1]).toBeUndefined()
    })
  })
})

describe('createInlineGridEdit select post-commit move', () => {
  // A select commits from a body-portalled popup, so its move to the next cell
  // waits for the next frame. When the user has opened another editor before
  // that frame, the late move must not take the focus out of it: refocusing the
  // cell closed the new editor at once (the e2e flake on the activity cell).
  function withSelectController(body: (edit: ReturnType<typeof createInlineGridEdit<Row>>, handle: { move: ReturnType<typeof vi.fn>; focusActive: ReturnType<typeof vi.fn>; focusCell: ReturnType<typeof vi.fn> }, runFrames: () => void) => void): void {
    const frames: FrameRequestCallback[] = []
    const raf = vi.spyOn(window, 'requestAnimationFrame').mockImplementation((callback) => {
      frames.push(callback)

      return frames.length
    })
    try {
      createRoot((dispose) => {
        const edit = createInlineGridEdit<Row>({
          rows: () => [{ id: 1, name: 'a' }],
          fieldFor: (colKey) => (colKey === 'kind' ? { key: 'kind', name: 'kind', type: 'select' } : { key: 'name', name: 'name', type: 'text' }) as never,
          isInlineEditable: () => true,
          seedDraft: (row) => ({ name: row.name, kind: 0 }),
          saveRow: () => Promise.resolve(),
        })
        const handle = { move: vi.fn(), focusActive: vi.fn(), focusCell: vi.fn() }
        edit.setMoveHandle(handle)
        try {
          body(edit, handle, () => { for (const frame of frames.splice(0)) frame(0) })
        } finally {
          dispose()
        }
      })
    } finally {
      raf.mockRestore()
    }
  }

  it('runs the move on the next frame when nothing else opened', () => {
    withSelectController((edit, handle, runFrames) => {
      edit.beginEdit(1, 'kind')
      edit.commitCell(2, 'stay')
      expect(handle.focusActive).not.toHaveBeenCalled()
      runFrames()
      expect(handle.focusActive).toHaveBeenCalledTimes(1)
    })
  })

  it('skips the move when the user opened another editor before the frame', () => {
    withSelectController((edit, handle, runFrames) => {
      edit.beginEdit(1, 'kind')
      edit.commitCell(2, 'stay')
      edit.beginEdit(1, 'name') // the user moved on within the same frame
      runFrames()
      expect(handle.focusActive).not.toHaveBeenCalled()
      expect(handle.move).not.toHaveBeenCalled()
      expect(edit.editCell()).toEqual({ rowId: 1, colKey: 'name' })
    })
  })
})

describe('createInlineGridEdit leave-page guard (#1096)', () => {
  it('asks only while a row has unsaved changes, and stops once the row is saved', async () => {
    await withController({}, async (edit) => {
      await Promise.resolve() // let the mount finish: the user edits a mounted grid
      expect(unloadAsks()).toBe(false)
      edit.beginEdit(1, 'name') // a seeded draft alone is no change
      expect(unloadAsks()).toBe(false)
      edit.setDraftField(1, 'name', 'b')
      expect(unloadAsks()).toBe(true)
      await edit.flushRow(1)
      expect(unloadAsks()).toBe(false)
    })
  })

  it('keeps asking after a failed save, and stops once the change is discarded', async () => {
    await withController({ saveRow: () => Promise.reject(new Error('boom')) }, async (edit) => {
      edit.beginEdit(1, 'name')
      edit.setDraftField(1, 'name', 'b')
      await edit.flushRow(1)
      expect(unloadAsks()).toBe(true)
      edit.resetRow(1)
      expect(unloadAsks()).toBe(false)
    })
  })

  it('stops asking once the grid unmounted with a row still unsaved and has sent it', async () => {
    const { edit, dispose } = createRoot((dispose) => ({
      edit: createInlineGridEdit<Row>({
        rows: () => [{ id: 1, name: 'a' }],
        fieldFor: () => ({ key: 'name', type: 'text' }) as never,
        isInlineEditable: () => true,
        seedDraft: (row) => ({ name: row.name }),
        saveRow: () => Promise.resolve(),
      }),
      dispose,
    }))
    edit.beginEdit(1, 'name')
    edit.setDraftField(1, 'name', 'b')
    expect(unloadAsks()).toBe(true)
    dispose()
    await settle() // the save the unmount sends holds the page until it is done
    expect(unloadAsks()).toBe(false)
  })

  it('asks while an open editor holds typed text nothing has committed yet', async () => {
    await withController({}, async (edit) => {
      await Promise.resolve()
      edit.beginEdit(1, 'name')
      edit.notePendingInput(true) // the editor reports typed text
      expect(unloadAsks()).toBe(true)
      edit.notePendingInput(false) // typed back to the value it opened with
      expect(unloadAsks()).toBe(false)
      edit.notePendingInput(true)
      edit.cancelCell() // Escape drops the typed text
      expect(unloadAsks()).toBe(false)
    })
  })

  // An edit back to the value the row was opened with, made while a save runs:
  // once that save is done the row differs from what the server holds, and the
  // prompt and the row's unsaved cue must follow, also when that follow-up save
  // fails.
  for (const outcome of ['running', 'failed'] as const) {
    it(`keeps asking while the follow-up of an edit back is ${outcome}`, async () => {
      let finishFirst: () => void = () => undefined
      let finishSecond: () => void = () => undefined
      let failSecond: (error: Error) => void = () => undefined
      const saveRow = vi.fn(() => Promise.resolve()) // the save of the unsaved row as the test grid goes
        .mockImplementationOnce(() => new Promise<void>((resolve) => { finishFirst = resolve }))
        .mockImplementationOnce(() => new Promise<void>((resolve, reject) => { finishSecond = resolve; failSecond = reject }))
      await withController({ saveRow, invalidFields: () => [] }, async (edit) => {
        await Promise.resolve()
        let cue = false // what the row's unsaved cue shows
        createRoot(() => createEffect(() => { cue = edit.isDirty(1) }))
        edit.beginEdit(1, 'name')
        edit.commitCell('b') // the first save starts
        edit.beginEdit(1, 'name')
        edit.commitCell('a') // back to the opening value while it runs
        expect(unloadAsks()).toBe(true) // the first save is still running
        finishFirst()
        await settle()
        expect(saveRow).toHaveBeenCalledTimes(2)
        if (outcome === 'failed') {
          failSecond(new Error('refused'))
          await settle()
        }

        expect(cue).toBe(true)
        expect(unloadAsks()).toBe(true)
        finishSecond() // a save still running as the grid goes holds the page
        await settle()
      })
    })
  }

  it('keeps asking when the open cell is activated again (a double-click inside its editor)', async () => {
    await withController({}, async (edit) => {
      await Promise.resolve()
      edit.beginEdit(1, 'name')
      edit.notePendingInput(true, 'typed')
      expect(edit.beginEdit(1, 'name')).toBe(true)
      expect(unloadAsks()).toBe(true)
    })
  })
})

describe('createInlineGridEdit save after the grid is left (#1096)', () => {
  beforeEach(() => dismissGridLeaveNotices())

  // A grid whose page is left while row 1 holds the unsaved name 'b'.
  function leftGrid(overrides: Partial<InlineGridEditConfig<Row>>): { edit: ReturnType<typeof createInlineGridEdit<Row>>; dispose: () => void } {
    const grid = createRoot((dispose) => ({
      edit: createInlineGridEdit<Row>({
        rows: () => [{ id: 1, name: 'a' }],
        fieldFor: () => ({ key: 'name', type: 'text' }) as never,
        isInlineEditable: () => true,
        seedDraft: (row) => ({ name: row.name }),
        saveRow: () => Promise.resolve(),
        describeRow: (draft) => `row ${String(draft.name)}`,
        saveErrorMessage: (caught) => `reason: ${(caught as Error).message}`,
        ...overrides,
      }),
      dispose,
    }))
    grid.edit.beginEdit(1, 'name')
    grid.edit.setDraftField(1, 'name', 'b')

    return grid
  }

  it('shows a save that fails after the unmount, with the row and the reason', async () => {
    const saveRow = vi.fn(() => Promise.reject(new Error('Project is no longer active.')))
    leftGrid({ saveRow }).dispose()
    await settle()

    expect(saveRow).toHaveBeenCalledWith({ name: 'b' }, { id: 1, name: 'a' })
    expect(gridLeaveNotices()).toEqual([m.grid_leave_not_saved({ entry: 'row b', reason: 'reason: Project is no longer active.' })])
  })

  // The row is sent as the grid goes (e.g. Alt+2 with an unsaved row): until
  // that request has settled, a reload would cut it off unseen.
  for (const outcome of ['succeeds', 'fails'] as const) {
    it(`asks before a reload while the save sent on leaving the grid runs, until it ${outcome}`, async () => {
      let finish: () => void = () => undefined
      const saveRow = vi.fn(() => new Promise<void>((resolve, reject) => {
        finish = outcome === 'succeeds' ? resolve : () => { reject(new Error('overlap')) }
      }))
      leftGrid({ saveRow }).dispose()

      expect(saveRow).toHaveBeenCalledTimes(1)
      expect(unloadAsks()).toBe(true)
      finish()
      await settle()
      expect(unloadAsks()).toBe(false)
    })
  }

  it('shows the failure of a save that was still running when the grid unmounted', async () => {
    let refuse: (error: Error) => void = () => undefined
    const saveRow = vi.fn(() => new Promise<void>((_resolve, reject) => { refuse = reject }))
    const { edit, dispose } = leftGrid({ saveRow })
    const flushing = edit.flushRow(1) // e.g. focus left the table for the nav link
    dispose()
    refuse(new Error('overlap'))
    await flushing

    expect(saveRow).toHaveBeenCalledTimes(1) // the unmount does not post it again
    expect(gridLeaveNotices()).toEqual([m.grid_leave_not_saved({ entry: 'row b', reason: 'reason: overlap' })])
  })

  it('shows nothing for a successful save after the unmount, nor for a failure while the grid is mounted', async () => {
    leftGrid({}).dispose()
    await settle()
    expect(gridLeaveNotices()).toEqual([])

    const { edit, dispose } = leftGrid({ saveRow: () => Promise.reject(new Error('boom')) })
    await edit.flushRow(1)
    expect(edit.rowErrors[1]).toBe('reason: boom') // the row shows it in place
    expect(gridLeaveNotices()).toEqual([])
    edit.resetRow(1)
    dispose()
  })
  it('does not post an incomplete new row on unmount, and names its missing fields', async () => {
    const saveRow = vi.fn(() => Promise.reject(new Error('Project ID must be positive')))
    const labels: Record<string, string> = { name: 'Name', project: 'Project', activity: 'Activity' }
    leftGrid({
      saveRow,
      isNewRow: () => true,
      seedDraft: (row) => ({ name: row.name, project: 0, activity: 0 }),
      fieldFor: (key) => ({ name: key, label: () => labels[key] ?? key, type: 'text' }),
      invalidFields: (draft) => ['project', 'activity'].filter((key) => draft[key] === 0),
    }).dispose()
    await settle()

    expect(saveRow).not.toHaveBeenCalled()
    expect(gridLeaveNotices()).toEqual([m.grid_leave_incomplete({ entry: 'row b', fields: 'Project and Activity' })])
  })

  it('keeps an untouched new row clean when its seed moves with the clock', async () => {
    // A worklog row's suggested end follows the wall clock, so a fresh seed taken
    // later differs from the one the draft was seeded with.
    let suggestedEnd = '11:20'
    const saveRow = vi.fn(() => Promise.resolve())
    const { edit, dispose } = createRoot((dispose) => ({
      edit: createInlineGridEdit<Row>({
        rows: () => [{ id: -1, name: '' }],
        fieldFor: (key) => ({ name: key, label: () => key, type: 'text' }),
        isInlineEditable: () => true,
        seedDraft: (row) => ({ name: row.name, end: suggestedEnd, project: 0 }),
        saveRow,
        isNewRow: () => true,
        invalidFields: (draft) => (draft.project === 0 ? ['project'] : []),
      }),
      dispose,
    }))
    edit.beginEdit(-1, 'name') // "+" opens an editor on the fresh row
    suggestedEnd = '11:25'
    expect(edit.isDirty(-1)).toBe(false)
    dispose()
    await settle()

    expect(saveRow).not.toHaveBeenCalled()
    expect(gridLeaveNotices()).toEqual([])
  })

  it('takes over text still in the open editor when the grid goes, and saves the row once', async () => {
    const saveRow = vi.fn(() => Promise.resolve())
    const { edit, dispose } = createRoot((dispose) => ({
      edit: createInlineGridEdit<Row>({
        rows: () => [{ id: 1, name: 'a' }],
        fieldFor: (key) => ({ name: key, label: () => key, type: 'text' }),
        isInlineEditable: () => true,
        seedDraft: (row) => ({ name: row.name }),
        saveRow,
        invalidFields: () => [], // a complete row: a commit saves it at once
      }),
      dispose,
    }))
    edit.beginEdit(1, 'name')
    edit.notePendingInput(true, 'typed') // e.g. Alt+2 or Back with the focus in the editor
    dispose()
    edit.commitCell('typed') // the editor's blur as it is removed
    await settle()

    expect(saveRow).toHaveBeenCalledTimes(1)
    expect(saveRow).toHaveBeenCalledWith({ name: 'typed' }, { id: 1, name: 'a' })
  })

  // A save of the row is still running when the grid goes, and the row changed
  // again meanwhile: the newer state must still be sent once that save is done.
  function savingGrid(): { edit: ReturnType<typeof createInlineGridEdit<Row>>; dispose: () => void; saveRow: ReturnType<typeof vi.fn>; finishFirst: () => void } {
    let finishFirst: () => void = () => undefined
    const saveRow = vi.fn()
      .mockImplementationOnce(() => new Promise<void>((resolve) => { finishFirst = resolve }))
      .mockImplementation(() => Promise.resolve())
    const grid = createRoot((dispose) => ({
      edit: createInlineGridEdit<Row>({
        rows: () => [{ id: 1, name: 'a' }],
        fieldFor: (key) => ({ name: key, label: () => key, type: 'text' }),
        isInlineEditable: () => true,
        seedDraft: (row) => ({ name: row.name, end: '09:00' }),
        saveRow,
        invalidFields: () => [], // complete: every commit saves at once
      }),
      dispose,
    }))
    grid.edit.beginEdit(1, 'name')
    grid.edit.commitCell('b') // the first save starts and is held open
    expect(saveRow).toHaveBeenCalledTimes(1)
    grid.edit.beginEdit(1, 'end')

    return { ...grid, saveRow, finishFirst: () => finishFirst() }
  }

  it('sends an edit made during a running save once that save is done, after the grid is gone', async () => {
    const { edit, dispose, saveRow, finishFirst } = savingGrid()
    edit.commitCell('10:00') // committed while the first save runs
    dispose()
    finishFirst()
    await settle()

    expect(saveRow).toHaveBeenCalledTimes(2)
    expect(saveRow).toHaveBeenLastCalledWith({ name: 'b', end: '10:00' }, { id: 1, name: 'a' })
  })

  it('sends text left in the open editor of a saving row once that save is done', async () => {
    const { edit, dispose, saveRow, finishFirst } = savingGrid()
    edit.notePendingInput(true, '10:00') // typed, then Alt+2 with the focus still in the editor
    dispose()
    finishFirst()
    await settle()

    expect(saveRow).toHaveBeenCalledTimes(2)
    expect(saveRow).toHaveBeenLastCalledWith({ name: 'b', end: '10:00' }, { id: 1, name: 'a' })
  })

  // The edit is sent only once the running save is done, and the grid's own
  // prompt went with the grid: the browser asks until it has been sent.
  it('asks before a reload while an edit made during a running save waits for it, after the grid is gone', async () => {
    const { edit, dispose, saveRow, finishFirst } = savingGrid()
    edit.commitCell('10:00')
    dispose()
    expect(unloadAsks()).toBe(true)
    finishFirst()
    await settle()

    expect(saveRow).toHaveBeenCalledTimes(2)
    expect(unloadAsks()).toBe(false)
  })

  // The server holds the first save's values once it is done: what changed
  // since is measured against those, and a created row is updated afterwards,
  // never created twice. Both hold whether or not the grid is still there.
  // The rows are a memo in the grid's root, as on the worklog page: once the
  // grid is gone it no longer follows the list. `listed` false is a saved row
  // the refetched list does not show (a date outside the shown range).
  function rowSavingGrid(start: Row, listed = true): { edit: ReturnType<typeof createInlineGridEdit<Row>>; dispose: () => void; saveRow: ReturnType<typeof vi.fn>; finishFirst: (saved: Row) => void } {
    let finishFirst: (saved: Row) => void = () => undefined
    const saveRow = vi.fn()
      .mockImplementationOnce(() => new Promise<Row>((resolve) => { finishFirst = resolve }))
      .mockImplementation(() => Promise.resolve())
    const grid = createRoot((dispose) => {
      const [list, setList] = createSignal<Row[]>([start])
      const rows = createMemo(() => list())

      return {
        setList,
        edit: createInlineGridEdit<Row>({
          rows,
          fieldFor: (key) => ({ name: key, label: () => key, type: 'text' }),
          isInlineEditable: () => true,
          isNewRow: (row) => row.id <= 0,
          seedDraft: (row) => ({ name: row.name, end: '09:00' }),
          saveRow,
          invalidFields: () => [],
        }),
        dispose,
      }
    })
    grid.edit.beginEdit(start.id, 'name')
    grid.edit.commitCell('b') // the first save starts and is held open
    grid.edit.beginEdit(start.id, 'end')

    // The page refetches its list, then the save answers with the saved row.
    return {
      edit: grid.edit,
      dispose: grid.dispose,
      saveRow,
      finishFirst: (saved) => {
        grid.setList(listed ? [saved] : [])
        finishFirst(saved)
      },
    }
  }

  // The refetch drops a created row outside the shown range before its create
  // settles; the edit made meanwhile moves to the created id, and its save fails.
  it('asks before a reload while the failed update of a created row the list does not show waits', async () => {
    let finishCreate: (saved: Row) => void = () => undefined
    const saveRow = vi.fn()
      .mockImplementationOnce(() => new Promise<Row>((resolve) => { finishCreate = resolve }))
      .mockImplementation(() => Promise.reject(new Error('overlap')))
    await createRoot(async (dispose) => {
      try {
        const [list, setList] = createSignal<Row[]>([{ id: -1, name: 'a' }])
        const rows = createMemo(() => list())
        const edit = createInlineGridEdit<Row>({
          rows,
          fieldFor: (key) => ({ name: key, label: () => key, type: 'text' }),
          isInlineEditable: () => true,
          isNewRow: (row) => row.id <= 0,
          seedDraft: (row) => ({ name: row.name, end: '09:00' }),
          saveRow,
          invalidFields: () => [],
        })
        edit.beginEdit(-1, 'name')
        edit.commitCell('b') // the create starts
        edit.beginEdit(-1, 'end')
        edit.commitCell('10:00') // edited during the create
        setList([]) // the refetch: the created row lies outside the shown range
        finishCreate({ id: 7, name: 'b' })
        await settle()

        expect(saveRow).toHaveBeenCalledTimes(2)
        expect(saveRow).toHaveBeenLastCalledWith({ name: 'b', end: '10:00' }, { id: 7, name: 'b' })
        expect(edit.drafts[7]).toEqual({ name: 'b', end: '10:00' })
        expect(unloadAsks()).toBe(true)
      } finally {
        dispose()
      }
    })
  })

  for (const left of [false, true]) {
    const when = left ? 'after the grid is gone' : 'while the grid stays'

    it(`updates a created row with an edit made during its create, ${when}`, async () => {
      const { edit, dispose, saveRow, finishFirst } = rowSavingGrid({ id: -1, name: 'a' })
      edit.commitCell('10:00')
      if (left) {
        dispose()
        expect(unloadAsks()).toBe(true) // the create runs: a reload would drop the edit
      }
      finishFirst({ id: 7, name: 'b' })
      await settle()

      expect(saveRow).toHaveBeenCalledTimes(2)
      expect(saveRow).toHaveBeenLastCalledWith({ name: 'b', end: '10:00' }, { id: 7, name: 'b' })
      // The page's hold, taken under the temp id, ends with the re-keyed save.
      expect(unloadAsks()).toBe(false)
      dispose()
    })

    it(`updates a created row the refetched list does not show, ${when}`, async () => {
      const { edit, dispose, saveRow, finishFirst } = rowSavingGrid({ id: -1, name: 'a' }, false)
      edit.commitCell('10:00')
      if (left) {
        dispose()
      }
      finishFirst({ id: 7, name: 'b' })
      await settle()

      expect(saveRow).toHaveBeenCalledTimes(2)
      expect(saveRow).toHaveBeenLastCalledWith({ name: 'b', end: '10:00' }, { id: 7, name: 'b' })
      dispose()
    })

    it(`sends an edit back to the value the row was opened with during its save, ${when}`, async () => {
      const { edit, dispose, saveRow, finishFirst } = rowSavingGrid({ id: 1, name: 'a' })
      edit.beginEdit(1, 'name')
      edit.commitCell('a') // back to what the row held before the first save
      if (left) {
        dispose()
      }
      finishFirst({ id: 1, name: 'b' })
      await settle()

      expect(saveRow).toHaveBeenCalledTimes(2)
      // Sent as an update of the row the first save answered with (its version).
      expect(saveRow).toHaveBeenLastCalledWith({ name: 'a', end: '09:00' }, { id: 1, name: 'b' })
      dispose()
    })

    // The worklog lists the created row before its refetch is done, so the
    // user can open it while the create has not answered yet (#1117). The edit
    // made to the new row during its create then belongs on the created entry,
    // next to the edits made on the opened row; the new row is never sent
    // again, which would create the entry a second time.
    const createdRowOpened = async (editOpened: (edit: ReturnType<typeof createInlineGridEdit<Row>>) => void): Promise<ReturnType<typeof vi.fn>> => {
      const { edit, dispose, saveRow, finishFirst } = rowSavingGrid({ id: -1, name: 'a' })
      edit.commitCell('10:00') // edited while the create is out
      finishFirst({ id: 7, name: 'b' }) // the page lists the created row ...
      edit.beginEdit(7, 'name') // ... and the user opens it before the create answers
      editOpened(edit)
      if (left) {
        dispose()
      }
      await settle()
      dispose()
      for (const [, row] of saveRow.mock.calls.slice(1)) {
        expect((row as Row).id).toBeGreaterThan(0)
      }

      return saveRow
    }

    it(`updates a created row the user opened during its create with an edit made meanwhile, ${when}`, async () => {
      const saveRow = await createdRowOpened(() => undefined)

      expect(saveRow).toHaveBeenCalledTimes(2)
      expect(saveRow).toHaveBeenLastCalledWith({ name: 'b', end: '10:00' }, { id: 7, name: 'b' })
    })

    it(`keeps an edit of another field made on the opened created row, ${when}`, async () => {
      const saveRow = await createdRowOpened((edit) => edit.setDraftField(7, 'name', 'c'))

      expect(saveRow).toHaveBeenLastCalledWith({ name: 'c', end: '10:00' }, { id: 7, name: 'b' })
    })

    it(`keeps the opened created row's value of a field edited on both rows, ${when}`, async () => {
      const saveRow = await createdRowOpened((edit) => edit.setDraftField(7, 'end', '11:00'))

      expect(saveRow).toHaveBeenLastCalledWith({ name: 'b', end: '11:00' }, { id: 7, name: 'b' })
    })
  }

  // An editor open on a row whose save settles stays usable: its commit lands in
  // the row's draft and is saved (#1117 review).
  it('saves a commit made in an editor that was open on the row while its save settled', async () => {
    const { edit, dispose, saveRow, finishFirst } = rowSavingGrid({ id: 1, name: 'a' })
    finishFirst({ id: 1, name: 'b' }) // the editor on end stays open, nothing typed
    await settle()
    edit.commitCell('10:00')
    await settle()
    dispose()

    expect(saveRow).toHaveBeenCalledTimes(2)
    // Sent as an update of the row the first save answered with (its version, #1118).
    expect(saveRow).toHaveBeenLastCalledWith({ name: 'b', end: '10:00' }, { id: 1, name: 'b' })
  })

  for (const listed of [true, false]) {
    it(`saves a commit in an editor open on a new row whose create settled unchanged on the created row, ${listed ? 'listed' : 'not listed yet'}`, async () => {
      const { edit, dispose, saveRow, finishFirst } = rowSavingGrid({ id: -1, name: 'a' }, listed)
      // The server stores the name as B: the created row differs from what was
      // sent, which alone is no edit to save.
      finishFirst({ id: 7, name: 'B' }) // the editor on end stays open, nothing typed
      await settle()
      expect(saveRow).toHaveBeenCalledTimes(1)
      expect(edit.drafts[-1]).toBeUndefined()
      edit.commitCell('10:00')
      await settle()
      dispose()

      expect(saveRow).toHaveBeenCalledTimes(2)
      expect(saveRow).toHaveBeenLastCalledWith({ name: 'B', end: '10:00' }, { id: 7, name: 'B' })
    })
  }

  it('saves a commit in an editor whose clean draft a flush dropped meanwhile', async () => {
    const saveRow = vi.fn(() => Promise.resolve())
    await withController({ saveRow, invalidFields: () => [] }, async (edit) => {
      edit.beginEdit(1, 'name')
      await edit.flushRow(1) // e.g. the page is hidden: nothing changed, nothing to save
      expect(edit.drafts[1]).toBeUndefined()
      edit.commitCell('b')
      await settle()

      expect(saveRow).toHaveBeenCalledTimes(1)
      expect(saveRow).toHaveBeenCalledWith({ name: 'b' }, { id: 1, name: 'a' })
    })
  })

  it('leaves no draft when an editor open across its row\'s save is cancelled unchanged', async () => {
    const { edit, dispose, saveRow, finishFirst } = rowSavingGrid({ id: 1, name: 'a' })
    finishFirst({ id: 1, name: 'b' })
    await settle()
    edit.cancelCell()
    await settle()
    dispose()

    expect(edit.drafts[1]).toBeUndefined()
    expect(edit.isDirty(1)).toBe(false)
    expect(saveRow).toHaveBeenCalledTimes(1)
  })

  type GridEdit = ReturnType<typeof createInlineGridEdit<Row>>
  const editorsLeftOpen: [string, (edit: GridEdit) => void, (edit: GridEdit) => void][] = [
    ['an editor that a Tab during the create left open on the new row', (edit) => {
      edit.commitCell('10:00', 'right') // Tab takes the end and stays in the row ...
      edit.beginEdit(-1, 'name') // ... in the next cell's editor
    }, () => undefined],
    ['the created row\'s open editor after the create-time edit joined it', (edit) => edit.commitCell('10:00'), (edit) => edit.beginEdit(7, 'name')],
  ]
  for (const [where, duringCreate, onCreatedRow] of editorsLeftOpen) {
    it(`saves a commit in ${where}`, async () => {
      const { edit, dispose, saveRow, finishFirst } = rowSavingGrid({ id: -1, name: 'a' })
      duringCreate(edit)
      finishFirst({ id: 7, name: 'b' })
      onCreatedRow(edit)
      await settle()
      edit.commitCell('c')
      await settle()
      dispose()

      expect(saveRow).toHaveBeenCalledTimes(3) // the create, the update with the end, the commit
      expect(saveRow).toHaveBeenLastCalledWith({ name: 'c', end: '10:00' }, { id: 7, name: 'b' })
    })
  }

  it('reopens an editor on the created row when the create-time edit of its field joins it', async () => {
    const { edit, dispose, saveRow, finishFirst } = rowSavingGrid({ id: -1, name: 'a' })
    edit.commitCell('10:00')
    finishFirst({ id: 7, name: 'b' })
    edit.beginEdit(7, 'end') // opens showing the created row's 09:00
    const { opened, stop } = watchOpenedValues(edit)
    await settle()
    edit.commitCell(opened.at(-1) as string) // the editor commits the text it shows
    await settle()
    stop()
    dispose()

    expect(opened).toEqual(['09:00', '10:00'])
    expect(saveRow).toHaveBeenLastCalledWith({ name: 'b', end: '10:00' }, { id: 7, name: 'b' })
  })

  it('keeps text typed into the created row\'s open editor over the create-time edit of its field', async () => {
    const { edit, dispose, saveRow, finishFirst } = rowSavingGrid({ id: -1, name: 'a' })
    edit.commitCell('10:00')
    finishFirst({ id: 7, name: 'b' })
    edit.beginEdit(7, 'end')
    edit.notePendingInput(true, '11:00') // typed, not committed yet
    const { opened, stop } = watchOpenedValues(edit)
    await settle()
    expect(opened).toEqual(['09:00']) // the editor keeps the typed text
    expect(edit.draftValue(7, 'end')).toBe('10:00') // the draft took the create-time edit
    edit.commitCell('11:00')
    await settle()
    stop()
    dispose()

    expect(saveRow).toHaveBeenLastCalledWith({ name: 'b', end: '11:00' }, { id: 7, name: 'b' })
  })

  it('keeps the create-time edit of a field when the text typed into the created row\'s open editor on it is dropped', async () => {
    const { edit, dispose, saveRow, finishFirst } = rowSavingGrid({ id: -1, name: 'a' })
    edit.commitCell('10:00')
    finishFirst({ id: 7, name: 'b' })
    edit.beginEdit(7, 'end')
    edit.notePendingInput(true, '11:00') // typed, not committed yet
    await settle()
    edit.cancelCell() // Escape drops the typed text
    await edit.flushRow(7) // the user leaves the row
    await settle()
    dispose()

    expect(saveRow).toHaveBeenLastCalledWith({ name: 'b', end: '10:00' }, { id: 7, name: 'b' })
  })

  // The worklog removes the new row before its refetch. Chromium blurs the
  // removed editor, which commits its text; Firefox and WebKit fire no event,
  // so text typed there had not reached the draft when the create answered,
  // and the editor reopened on the created row without it (#1122).
  it('saves text typed into a new row\'s open editor when its create answers without a blur', async () => {
    const { edit, dispose, saveRow, finishFirst } = rowSavingGrid({ id: -1, name: 'a' })
    edit.notePendingInput(true, '10:00') // typed, not committed
    finishFirst({ id: 7, name: 'b' }) // the new row leaves the list: no blur
    await settle()
    const cell = edit.editCell()
    edit.notePendingInput(false) // the editor reopened there shows the draft

    expect(cell).toEqual({ rowId: 7, colKey: 'end' })
    expect(edit.draftValue(7, 'end')).toBe('10:00')
    expect(edit.drafts[-1]).toBeUndefined()
    expect(saveRow).toHaveBeenCalledTimes(2)
    expect(saveRow).toHaveBeenLastCalledWith({ name: 'b', end: '10:00' }, { id: 7, name: 'b' })
    dispose()
  })


  it('reopens the editor on the created row without the keystroke that opened it', async () => {
    const { edit, dispose, saveRow, finishFirst } = rowSavingGrid({ id: -1, name: 'a' })
    edit.beginEdit(-1, 'name', 'x') // typing x opened the editor ...
    edit.notePendingInput(true, 'xyz') // ... and the user went on typing
    finishFirst({ id: 7, name: 'b' })
    await settle()

    expect(edit.editCell()).toEqual({ rowId: 7, colKey: 'name' })
    expect(edit.seedChar()).toBeUndefined()
    expect(saveRow).toHaveBeenLastCalledWith({ name: 'xyz', end: '09:00' }, { id: 7, name: 'b' })
    dispose()
  })

  it('does not reopen the editor on the created row when the user moved to a cell of another row during the create', async () => {
    const table = document.createElement('table')
    const other = table.createTBody().insertRow().insertCell()
    other.dataset.rowId = '3'
    other.tabIndex = 0
    document.body.append(table)
    const { edit, dispose, saveRow, finishFirst } = rowSavingGrid({ id: -1, name: 'a' })
    edit.setTableEl(table)
    edit.notePendingInput(true, '10:00')
    other.focus()
    finishFirst({ id: 7, name: 'b' })
    await settle()
    const cell = edit.editCell()
    const calls = [...saveRow.mock.calls]
    dispose()
    table.remove()

    expect(cell).toBeNull()
    expect(calls.at(-1)).toEqual([{ name: 'b', end: '10:00' }, { id: 7, name: 'b' }])
  })

  for (const colKey of ['name', 'end']) {
    it(`${colKey === 'end' ? 'reopens' : 'does not reopen'} the editor on the created row when the user moved to ${colKey === 'end' ? 'its own cell' : 'another of its cells'} there during the create`, async () => {
      const table = document.createElement('table')
      const cell = table.createTBody().insertRow().insertCell()
      cell.dataset.rowId = '7'
      cell.dataset.colKey = colKey
      cell.tabIndex = 0
      document.body.append(table)
      const { edit, dispose, saveRow, finishFirst } = rowSavingGrid({ id: -1, name: 'a' })
      edit.setTableEl(table)
      edit.notePendingInput(true, '10:00')
      cell.focus() // the user clicks a cell of the created row the list shows
      finishFirst({ id: 7, name: 'b' })
      await settle()
      const open = edit.editCell()
      const calls = [...saveRow.mock.calls]
      dispose()
      table.remove()

      expect(open).toEqual(colKey === 'end' ? { rowId: 7, colKey: 'end' } : null)
      if (colKey === 'name') {
        expect(calls.at(-1)).toEqual([{ name: 'b', end: '10:00' }, { id: 7, name: 'b' }])
      }
    })
  }

  // The editor reopened on the created row takes the focus as it mounts: a
  // user who went to a control outside the grid meanwhile keeps it, as the
  // resumed edit after a create does (#588).
  for (const typed of [false, true]) {
    it(`does not reopen the editor on the created row when the focus left the grid during the create, ${typed ? 'with' : 'without'} typed text`, async () => {
      const table = document.createElement('table')
      const outside = document.createElement('button')
      document.body.append(table, outside)
      const { edit, dispose, saveRow, finishFirst } = rowSavingGrid({ id: -1, name: 'a' })
      edit.setTableEl(table)
      if (typed) {
        edit.notePendingInput(true, '10:00')
      }
      outside.focus()
      finishFirst({ id: 7, name: 'b' })
      await settle()
      const cell = edit.editCell()
      const calls = [...saveRow.mock.calls]
      const draft = edit.drafts[7]
      dispose()
      table.remove()
      outside.remove()

      expect(cell).toBeNull()
      if (typed) {
        expect(calls).toHaveLength(2)
        expect(calls.at(-1)).toEqual([{ name: 'b', end: '10:00' }, { id: 7, name: 'b' }])
      } else {
        expect(calls).toHaveLength(1)
        expect(draft).toBeUndefined()
      }
    })
  }

  it('keeps the saved identity of a moved row opened during its save, and takes only the edited field', async () => {
    // A holiday is keyed by its day: moving it re-keys the row, and the save
    // finds it by originalDay. The row the user opened during the save already
    // carries the new day as originalDay; the draft edited during the save still
    // carries the old one, which it only sent, so it must not be taken over.
    interface Holiday { id: number; day: string; name: string }
    let finishFirst: (saved: Holiday) => void = () => undefined
    const saveRow = vi.fn()
      .mockImplementationOnce(() => new Promise<Holiday>((resolve) => { finishFirst = resolve }))
      .mockImplementation(() => Promise.resolve())
    const eve: Holiday = { id: 20261224, day: '2026-12-24', name: 'Eve' }
    const moved: Holiday = { id: 20261225, day: '2026-12-25', name: 'Eve' }
    await createRoot(async (dispose) => {
      try {
        const [list, setList] = createSignal<Holiday[]>([eve])
        const rows = createMemo(() => list())
        const edit = createInlineGridEdit<Holiday>({
          rows,
          fieldFor: (key) => ({ name: key, label: () => key, type: 'text' }),
          isInlineEditable: () => true,
          seedDraft: (row) => ({ id: row.id, day: row.day, name: row.name, originalDay: row.day }),
          saveRow,
          invalidFields: () => [],
        })
        edit.beginEdit(eve.id, 'day')
        edit.commitCell('2026-12-25') // the move: its save starts
        edit.beginEdit(eve.id, 'name')
        edit.commitCell('Christmas') // edited during the save
        setList([moved]) // the host lists the moved row from the save's answer
        edit.beginEdit(moved.id, 'name') // and the user opens it
        finishFirst(moved)
        await settle()

        expect(saveRow).toHaveBeenCalledTimes(2)
        expect(saveRow).toHaveBeenLastCalledWith({ id: 20261225, day: '2026-12-25', name: 'Christmas', originalDay: '2026-12-25' }, moved)
      } finally {
        dispose()
      }
    })
  })

  it('sends nothing more when the save fails and the row was edited back meanwhile', async () => {
    let failFirst: (error: Error) => void = () => undefined
    const saveRow = vi.fn()
      .mockImplementationOnce(() => new Promise<void>((_resolve, reject) => { failFirst = reject }))
      .mockImplementation(() => Promise.resolve())
    await withController({ saveRow, invalidFields: () => [] }, async (edit) => {
      edit.beginEdit(1, 'name')
      edit.commitCell('b')
      edit.beginEdit(1, 'name')
      edit.commitCell('a') // the server still holds 'a' once the save of 'b' fails
      failFirst(new Error('refused'))
      await settle()

      expect(saveRow).toHaveBeenCalledTimes(1)
      expect(edit.drafts[1]).toBeUndefined()
    })
  })

  // A grid left after row 1 was edited to 'b' and back to the opened value 'a'
  // while the save of 'b' runs; that save then fails with `error`.
  async function leaveEditedBackDuringFailedSave(error: Error): Promise<ReturnType<typeof vi.fn>> {
    let failFirst: (error: Error) => void = () => undefined
    const saveRow = vi.fn()
      .mockImplementationOnce(() => new Promise<void>((_resolve, reject) => { failFirst = reject }))
      .mockImplementation(() => Promise.resolve())
    const { edit, dispose } = createRoot((dispose) => ({
      edit: createInlineGridEdit<Row>({
        rows: () => [{ id: 1, name: 'a' }],
        fieldFor: () => ({ name: 'name', label: () => 'Name', type: 'text' }),
        isInlineEditable: () => true,
        seedDraft: (row) => ({ name: row.name }),
        saveRow,
        invalidFields: () => [],
      }),
      dispose,
    }))
    edit.beginEdit(1, 'name')
    edit.commitCell('b')
    edit.beginEdit(1, 'name')
    edit.commitCell('a') // back to the opened value while the save of 'b' runs
    dispose()
    failFirst(error)
    await settle()

    return saveRow
  }

  // The same after the grid is gone: the server holds what the user last chose,
  // so the page the user went to shows no failure for it.
  it('shows no failure after the unmount when the row was edited back during the failed save', async () => {
    const saveRow = await leaveEditedBackDuringFailedSave(new Error('Description cannot be longer than 255 characters'))

    expect(saveRow).toHaveBeenCalledTimes(1)
    expect(gridLeaveNotices()).toEqual([])
  })

  // The same, but the save got no answer: it may have committed, and the server
  // may hold 'b'. The value the row was opened with then is no proof of what is
  // stored, so the edit back to it is sent once that save is done.
  it('sends an edit back to the opened value after the unmount when the failed save may have committed', async () => {
    const saveRow = await leaveEditedBackDuringFailedSave(new TypeError('Failed to fetch')) // the answer was lost

    expect(saveRow).toHaveBeenCalledTimes(2)
    expect(saveRow).toHaveBeenLastCalledWith({ name: 'a' }, { id: 1, name: 'b' })
    expect(gridLeaveNotices()).toEqual([])
  })

  // The save failed after the grid was left, but the row changed during it: the
  // save of the newer state follows, and only its result is reported.
  for (const followUpFails of [false, true]) {
    it(`reports the failed save of a row edited during it only through its follow-up, which ${followUpFails ? 'fails' : 'succeeds'}`, async () => {
      let failFirst: (error: Error) => void = () => undefined
      const saveRow = vi.fn()
        .mockImplementationOnce(() => new Promise<void>((_resolve, reject) => { failFirst = reject }))
        .mockImplementation(() => (followUpFails ? Promise.reject(new Error('refused again')) : Promise.resolve()))
      const { edit, dispose } = createRoot((dispose) => ({
        edit: createInlineGridEdit<Row>({
          rows: () => [{ id: 1, name: 'a' }],
          fieldFor: () => ({ name: 'name', label: () => 'Name', type: 'text' }),
          isInlineEditable: () => true,
          seedDraft: (row) => ({ name: row.name }),
          saveRow,
          saveErrorMessage: (caught) => (caught as Error).message,
          invalidFields: () => [],
        }),
        dispose,
      }))
      edit.beginEdit(1, 'name')
      edit.commitCell('b')
      edit.beginEdit(1, 'name')
      edit.commitCell('c') // a newer edit while the save of 'b' runs
      dispose()
      failFirst(new Error('refused'))
      await settle()

      expect(saveRow).toHaveBeenCalledTimes(2)
      expect(saveRow).toHaveBeenLastCalledWith({ name: 'c' }, { id: 1, name: 'a' })
      expect(gridLeaveNotices()).toEqual(followUpFails ? [m.grid_leave_not_saved({ entry: '#1', reason: 'refused again' })] : [])
    })
  }
})

describe('createInlineGridEdit leave save of text in the open editor', () => {
  afterEach(() => { vi.useRealTimers() })

  // A shorthand day typed before midnight and taken over after it: the leave
  // save resolves it the way the editor's blur would at that moment.
  it('resolves a shorthand date when the grid takes it over, not when it was typed', async () => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(new Date(2026, 6, 31, 23, 59))
    const saveRow = vi.fn(() => Promise.resolve())
    const dateField = { name: 'date', label: () => 'Date', type: 'date', enhancedDate: true } as const
    const { edit, dispose } = createRoot((dispose) => ({
      edit: createInlineGridEdit<Row & { date: string }>({
        rows: () => [{ id: 1, name: 'a', date: '2026-07-30' }],
        fieldFor: () => dateField,
        isInlineEditable: () => true,
        seedDraft: (row) => ({ date: row.date }),
        saveRow,
        invalidFields: () => [],
      }),
      dispose,
    }))
    edit.beginEdit(1, 'date')
    const view = render(() => (
      <InlineEditor field={dateField} label="Date" initial="2026-07-30" options={() => []} onCommit={vi.fn()} onCancel={vi.fn()} onPendingChange={edit.notePendingInput} />
    ))
    fireEvent.input(view.getByRole('textbox'), { target: { value: '7' } })
    vi.setSystemTime(new Date(2026, 7, 1, 0, 1)) // midnight passes, then Alt+2
    view.unmount() // the editor goes first: it sits inside the grid
    dispose()
    await settle()

    expect(saveRow).toHaveBeenCalledWith({ date: '2026-08-07' }, { id: 1, name: 'a', date: '2026-07-30' })
  })
  // A number the editor cannot read ("1e") is refused, as on a commit; the
  // page the user went to says which field of which row was not saved.
  function numberGrid(saveRow: InlineGridEditConfig<Row & { factor: number }>['saveRow']) {
    const factorField = { name: 'factor', label: () => 'Factor', type: 'number' } as const
    const grid = createRoot((dispose) => ({
      edit: createInlineGridEdit<Row & { factor: number }>({
        rows: () => [{ id: 1, name: 'a', factor: 1 }],
        fieldFor: () => factorField,
        isInlineEditable: () => true,
        seedDraft: (row) => ({ factor: row.factor }),
        saveRow,
        describeRow: () => 'row a',
        invalidFields: () => [],
      }),
      dispose,
    }))
    grid.edit.beginEdit(1, 'factor')
    const view = render(() => (
      <InlineEditor field={factorField} label="Factor" initial={1} options={() => []} onCommit={vi.fn()} onCancel={vi.fn()} onPendingChange={grid.edit.notePendingInput} />
    ))
    const leave = (typed: string): void => {
      fireEvent.input(view.getByRole('textbox'), { target: { value: typed } })
      view.unmount()
      grid.dispose()
    }

    return leave
  }

  it('names the field and the row of an invalid number left in the open editor, and sends nothing for it', async () => {
    dismissGridLeaveNotices()
    const saveRow = vi.fn(() => Promise.resolve())
    numberGrid(saveRow)('1e')
    await settle()

    expect(saveRow).not.toHaveBeenCalled()
    expect(gridLeaveNotices()).toEqual([m.grid_leave_invalid_number({ entry: 'row a', field: 'Factor' })])
  })

  it('still saves a valid number left in the open editor, without a notice', async () => {
    dismissGridLeaveNotices()
    const saveRow = vi.fn(() => Promise.resolve())
    numberGrid(saveRow)('1.5')
    await settle()

    expect(saveRow).toHaveBeenCalledWith({ factor: 1.5 }, { id: 1, name: 'a', factor: 1 })
    expect(gridLeaveNotices()).toEqual([])
  })
})

// A delayed save of an old edit must not overwrite a newer edit of the same
// entry (#1118): every save names the version of the row it was edited from,
// and the server refuses one whose version moved on. The fake server below
// does what /tracking/save does.
describe('createInlineGridEdit versioned saves after the grid is left', () => {
  beforeEach(() => dismissGridLeaveNotices())

  interface VersionedRow extends Row { end: string; version: number }

  function fakeServer() {
    const stored: VersionedRow = { id: 1, name: 'a', end: '09:00', version: 1 }
    let holdNext = false
    let release: () => void = () => undefined
    const saveRow = vi.fn((draft: FormValues, row: VersionedRow): Promise<VersionedRow> => {
      if (row.version !== stored.version) {
        return Promise.reject(new Error('changed elsewhere'))
      }
      Object.assign(stored, draft, { version: stored.version + 1 })
      const answer = { ...stored }
      if (!holdNext) {
        return Promise.resolve(answer)
      }
      holdNext = false

      // The POST succeeded; the save still waits (the page refreshes its totals).
      return new Promise((resolve) => { release = () => resolve(answer) })
    })

    return { stored, saveRow, holdNextSave: () => { holdNext = true }, finishHeld: () => release() }
  }

  function grid(server: ReturnType<typeof fakeServer>) {
    return createRoot((dispose) => ({
      edit: createInlineGridEdit<VersionedRow>({
        rows: () => [{ ...server.stored }],
        fieldFor: (key) => ({ name: key, label: () => key, type: 'text' }),
        isInlineEditable: () => true,
        seedDraft: (row) => ({ name: row.name, end: row.end }),
        saveRow: server.saveRow,
        describeRow: (draft) => `row ${String(draft.name)}`,
        saveErrorMessage: (caught) => (caught as Error).message,
        invalidFields: () => [],
      }),
      dispose,
    }))
  }

  // The first grid saves 'b'; while that save still runs, an end time is typed
  // and the page is left. Its follow-up must name the version 'b' got.
  function leaveDuringSave(server: ReturnType<typeof fakeServer>): void {
    const first = grid(server)
    server.holdNextSave()
    first.edit.beginEdit(1, 'name')
    first.edit.commitCell('b')
    first.edit.beginEdit(1, 'end')
    first.edit.notePendingInput(true, '10:00')
    first.dispose()
  }

  it('sends the follow-up of a running save when nothing else changed the entry', async () => {
    const server = fakeServer()
    leaveDuringSave(server)
    server.finishHeld()
    await settle()

    expect(server.saveRow).toHaveBeenCalledTimes(2)
    expect(server.stored).toEqual({ id: 1, name: 'b', end: '10:00', version: 3 })
    expect(gridLeaveNotices()).toEqual([])
  })

  it('saves an edit made after a save that ended while an editor stayed open on the row', async () => {
    const server = fakeServer()
    const { edit, dispose } = grid(server)
    server.holdNextSave()
    edit.beginEdit(1, 'name')
    edit.commitCell('b')
    edit.beginEdit(1, 'end') // open while the save runs; nothing typed yet
    server.finishHeld()
    await settle()
    edit.commitCell('10:00')
    await settle()

    expect(server.saveRow).toHaveBeenCalledTimes(2)
    expect(server.stored).toEqual({ id: 1, name: 'b', end: '10:00', version: 3 })
    dispose()
  })

  it('reports the follow-up as not saved, and keeps the newer edit, when the entry was saved elsewhere meanwhile', async () => {
    const server = fakeServer()
    leaveDuringSave(server)
    const second = grid(server) // the user came back
    second.edit.beginEdit(1, 'name')
    second.edit.commitCell('c')
    await settle()
    expect(server.stored.name).toBe('c')
    server.finishHeld()
    await settle()

    expect(server.stored).toEqual({ id: 1, name: 'c', end: '09:00', version: 3 })
    expect(gridLeaveNotices()).toEqual([m.grid_leave_not_saved({ entry: 'row b', reason: 'changed elsewhere' })])
    second.dispose()
  })
})

// A save can answer with values another write of the app stored meanwhile (the
// worklog's Prolong set the end while a ticket save waited behind it). An edit
// made during the save keeps what it changed and takes the answered values for
// the rest, or its follow-up would send the old end back (#1118).
describe('an edit made during a save that answered with newer values', () => {
  it('takes the answered values for the fields it did not change', async () => {
    type VersionedRow = { id: number; name: string; end: string; version: number }
    let finishFirst: (row: VersionedRow) => void = () => undefined
    const saveRow = vi.fn()
      .mockImplementationOnce(() => new Promise<VersionedRow>((resolve) => { finishFirst = resolve }))
      .mockImplementation(() => Promise.resolve())
    const { edit, dispose } = createRoot((dispose) => ({
      edit: createInlineGridEdit<VersionedRow>({
        rows: () => [{ id: 1, name: 'a', end: '10:30', version: 4 }],
        fieldFor: (key) => ({ name: key, label: () => key, type: 'text' }),
        isInlineEditable: () => true,
        seedDraft: (row) => ({ name: row.name, end: row.end }),
        saveRow,
        invalidFields: () => [],
      }),
      dispose,
    }))
    edit.beginEdit(1, 'name')
    edit.commitCell('b') // the save of 'b' starts and is held open
    edit.beginEdit(1, 'name')
    edit.commitCell('c') // edited while it runs
    finishFirst({ id: 1, name: 'b', end: '12:00', version: 6 })
    await settle()

    expect(saveRow).toHaveBeenCalledTimes(2)
    expect(saveRow).toHaveBeenLastCalledWith({ name: 'c', end: '12:00' }, { id: 1, name: 'b', end: '12:00', version: 6 })
    dispose()
  })

  type VersionedRow = { id: number; name: string; end: string; version: number }

  // A row whose save of name 'b' is held open; it answers with the end another
  // write stored meanwhile, and the page refetches that row.
  function answeredGrid(): { edit: ReturnType<typeof createInlineGridEdit<VersionedRow>>; dispose: () => void; saveRow: ReturnType<typeof vi.fn>; finishFirst: () => void } {
    let finishFirst: (row: VersionedRow) => void = () => undefined
    const saveRow = vi.fn()
      .mockImplementationOnce(() => new Promise<VersionedRow>((resolve) => { finishFirst = resolve }))
      .mockImplementation(() => Promise.resolve())
    const answered = { id: 1, name: 'b', end: '12:00', version: 6 }
    const [rows, setRows] = createSignal<VersionedRow[]>([{ id: 1, name: 'a', end: '10:30', version: 4 }])
    const { edit, dispose } = createRoot((dispose) => ({
      edit: createInlineGridEdit<VersionedRow>({
        rows,
        fieldFor: (key) => ({ name: key, label: () => key, type: 'text' }),
        isInlineEditable: () => true,
        seedDraft: (row) => ({ name: row.name, end: row.end }),
        saveRow,
        invalidFields: () => [],
        onSaved: () => setRows([answered]), // the refetch
      }),
      dispose,
    }))
    edit.beginEdit(1, 'name')
    edit.commitCell('b') // the save of 'b' starts and is held open

    return { edit, dispose, saveRow, finishFirst: () => finishFirst(answered) }
  }

  it('takes the answered values into an editor left open on the row during the save', async () => {
    const { edit, dispose, saveRow, finishFirst } = answeredGrid()
    edit.beginEdit(1, 'name') // reopened while it runs, nothing changed yet
    finishFirst()
    await settle()
    edit.commitCell('c')
    await settle()

    expect(saveRow).toHaveBeenCalledTimes(2)
    expect(saveRow).toHaveBeenLastCalledWith({ name: 'c', end: '12:00' }, { id: 1, name: 'b', end: '12:00', version: 6 })
    dispose()
  })

  it('reopens an editor left open during the save on a field the answer changed', async () => {
    const { edit, dispose, saveRow, finishFirst } = answeredGrid()
    edit.beginEdit(1, 'end') // opens showing 10:30
    const { opened, stop } = watchOpenedValues(edit)
    finishFirst()
    await settle()
    edit.commitCell(opened.at(-1) as string) // the editor commits the text it shows
    await settle()
    stop()

    expect(opened).toEqual(['10:30', '12:00'])
    for (const [values] of saveRow.mock.calls.slice(1)) {
      expect(values).not.toMatchObject({ end: '10:30' })
    }
    dispose()
  })

  it('keeps the draft of an editor holding typed text when the answer changed a field, so leaving saves the text', async () => {
    const { edit, dispose, saveRow, finishFirst } = answeredGrid()
    edit.beginEdit(1, 'end')
    edit.notePendingInput(true, '11:00') // typed, not committed yet
    finishFirst()
    await settle()
    expect(edit.drafts[1]).toEqual({ name: 'b', end: '12:00' })
    dispose() // the user leaves the grid with the text still in the editor
    await settle()

    expect(saveRow).toHaveBeenLastCalledWith({ name: 'b', end: '11:00' }, { id: 1, name: 'b', end: '12:00', version: 6 })
  })

  it('keeps text typed into an editor left open during the save on a field the answer changed', async () => {
    const { edit, dispose, saveRow, finishFirst } = answeredGrid()
    edit.beginEdit(1, 'end')
    edit.notePendingInput(true, '11:00') // typed, not committed yet
    const { opened, stop } = watchOpenedValues(edit)
    finishFirst()
    await settle()
    edit.commitCell('11:00')
    await settle()
    stop()

    expect(opened).toEqual(['10:30'])
    expect(saveRow).toHaveBeenLastCalledWith({ name: 'b', end: '11:00' }, { id: 1, name: 'b', end: '12:00', version: 6 })
    dispose()
  })
})

// Some saves answer with no row (an admin endpoint answering in another shape):
// the grid then has only its refetched list, which can hold what another user
// stored meanwhile.
describe('a save answered without a row while an editor stays open on it', () => {
  type FlagRow = { id: number; name: string; active: boolean }

  // Saves the name B, holds that save while an editor opens on openOn, then
  // answers without a row after a refetch in which another user set it inactive.
  async function savedWithoutRow(openOn: string, duringSave: (edit: ReturnType<typeof createInlineGridEdit<FlagRow>>) => void = () => undefined) {
    let finishFirst: () => void = () => undefined
    const [rows, setRows] = createSignal<FlagRow[]>([{ id: 1, name: 'a', active: true }])
    const saveRow = vi.fn()
      .mockImplementationOnce(() => new Promise<void>((resolve) => {
        finishFirst = () => {
          setRows([{ id: 1, name: 'b', active: false }])
          resolve()
        }
      }))
      .mockImplementation(() => Promise.resolve())
    const { edit, dispose } = createRoot((dispose) => ({
      edit: createInlineGridEdit<FlagRow>({
        rows,
        fieldFor: (key) => ({ name: key, label: () => key, type: 'text' }),
        isInlineEditable: () => true,
        seedDraft: (row) => ({ name: row.name, active: row.active }),
        saveRow,
        invalidFields: () => [],
      }),
      dispose,
    }))
    edit.beginEdit(1, 'name')
    edit.commitCell('b') // the save starts and is held open
    edit.beginEdit(1, openOn) // opened while it runs, nothing changed yet
    const { opened, stop } = watchOpenedValues(edit)
    duringSave(edit)
    finishFirst()
    await settle()
    stop()

    return { edit, dispose, saveRow, opened }
  }

  it('takes the refetched row into the draft, so the next commit does not send stale fields back', async () => {
    const { edit, dispose, saveRow } = await savedWithoutRow('name')
    edit.commitCell('c')
    await settle()
    dispose()

    expect(saveRow).toHaveBeenLastCalledWith({ name: 'c', active: false }, { id: 1, name: 'b', active: false })
  })

  it('sends an edit made during the save over the refetched row, not over the fields as they were before', async () => {
    const { dispose, saveRow } = await savedWithoutRow('name', (edit) => edit.commitCell('c'))
    dispose()

    expect(saveRow).toHaveBeenCalledTimes(2)
    expect(saveRow).toHaveBeenLastCalledWith({ name: 'c', active: false }, { id: 1, name: 'b', active: false })
  })

  it('sends an edit back to the opening value made during the save, though the refetched row holds the save', async () => {
    const { dispose, saveRow } = await savedWithoutRow('name', (edit) => edit.commitCell('a'))
    dispose()

    expect(saveRow).toHaveBeenCalledTimes(2)
    expect(saveRow).toHaveBeenLastCalledWith({ name: 'a', active: false }, { id: 1, name: 'b', active: false })
  })

  it('reopens an editor on a field the refetched row changed, so committing what it shows keeps that value', async () => {
    const { edit, dispose, saveRow, opened } = await savedWithoutRow('active')
    edit.commitCell(opened.at(-1) as boolean) // the editor commits the value it shows
    await settle()
    dispose()

    expect(opened).toEqual([true, false])
    expect(saveRow).toHaveBeenCalledTimes(1) // nothing changed against the refetched row
  })
})

// jsdom fires no blur when a focused input is removed, as Firefox and WebKit
// do not either: an editor whose row leaves the list, or is rendered anew from
// a new row object, goes without committing what was typed into it (#1122).
// The text goes on in the editor a re-rendered row opens again, uncommitted;
// a row that left keeps it in its draft.
describe('createInlineGridEdit editor removed without a blur (#1122)', () => {
  const textField: FieldDef = { name: 'name', label: () => 'name', type: 'text' }

  function mountGrid(start: Row[], saveRow: InlineGridEditConfig<Row>['saveRow'], onCommit?: InlineGridEditConfig<Row>['onCommit'], field: FieldDef = textField): { edit: ReturnType<typeof createInlineGridEdit<Row>>; setRows: (rows: Row[]) => void; type: (text: string) => void; input: () => HTMLInputElement | null; unmount: () => void } {
    const [rows, setRows] = createSignal<Row[]>(start)
    let edit!: ReturnType<typeof createInlineGridEdit<Row>>
    const { unmount } = render(() => {
      edit = createInlineGridEdit<Row>({
        rows, fieldFor: () => field, isInlineEditable: () => true, isNewRow: (row) => row.id <= 0,
        seedDraft: (row) => ({ name: row.name }), saveRow, invalidFields: () => [], onCommit,
      })

      return (
        <table><tbody><For each={rows()}>{(row) => (
          <tr><td data-row-id={row.id}>
            <Show when={edit.isEditing(row.id, 'name')} fallback={row.name}>
              <InlineEditor field={field} label="name" initial={edit.draftValue(row.id, 'name') ?? ''} seed={edit.seedChar()} options={() => []} onCommit={edit.commitCell} onCancel={edit.cancelCell} onPendingChange={edit.notePendingInput} />
            </Show>
          </td></tr>
        )}</For></tbody></table>
      )
    })
    const input = (): HTMLInputElement | null => document.querySelector('input')

    return {
      edit, setRows, input, unmount,
      type: (text) => {
        const control = input()!
        control.value = text
        control.dispatchEvent(new Event('input', { bubbles: true }))
      },
    }
  }

  // The text stays what it is, typing in progress: the reopened editor holds it
  // as typed, uncommitted, so the host does not normalise it ("9" to "09:00")
  // under the user's next keystrokes, and Escape still drops it.
  it('keeps text typed into an editor whose row a refetch renders anew in the reopened editor, uncommitted', async () => {
    const onCommit = vi.fn()
    const grid = mountGrid([{ id: 1, name: 'a' }], () => Promise.resolve(), onCommit)
    grid.edit.beginEdit(1, 'name')
    grid.type('typed')
    grid.setRows([{ id: 1, name: 'a' }]) // the same row as a new object
    await settle()

    expect(grid.input()?.value).toBe('typed')
    expect(grid.edit.draftValue(1, 'name')).toBe('a')
    expect(onCommit).not.toHaveBeenCalled()
    // A reload still asks first: the text is unsaved (#1096).
    const unload = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(unload)
    expect(unload.defaultPrevented).toBe(true)
    grid.unmount()
  })

  it('keeps a checkbox ticked in an editor whose row a refetch renders anew', async () => {
    const grid = mountGrid([{ id: 1, name: '' }], () => Promise.resolve(), undefined, { name: 'name', label: () => 'name', type: 'checkbox' })
    grid.edit.beginEdit(1, 'name')
    const box = grid.input()!
    box.checked = true
    box.dispatchEvent(new Event('input', { bubbles: true }))
    grid.setRows([{ id: 1, name: '' }])
    await settle()

    expect(grid.edit.draftValue(1, 'name')).toBe(true)
    expect(grid.input()?.checked).toBe(true)
    grid.unmount()
  })

  it('drops text typed into an editor whose row a refetch renders anew on Escape', async () => {
    const saveRow = vi.fn(() => Promise.resolve())
    const grid = mountGrid([{ id: 1, name: 'a' }], saveRow)
    grid.edit.beginEdit(1, 'name')
    grid.type('typed')
    grid.setRows([{ id: 1, name: 'a' }])
    await settle()
    grid.input()!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    await settle()

    expect(grid.input()).toBeNull()
    expect(grid.edit.isDirty(1)).toBe(false)
    expect(saveRow).not.toHaveBeenCalled()
    grid.unmount()
  })

  it('commits text typed into an editor whose row a refetch renders anew once, on Enter', async () => {
    const onCommit = vi.fn()
    const saveRow = vi.fn(() => Promise.resolve())
    const grid = mountGrid([{ id: 1, name: 'a' }], saveRow, onCommit)
    grid.edit.beginEdit(1, 'name')
    grid.type('typed')
    grid.setRows([{ id: 1, name: 'a' }])
    await settle()
    grid.input()!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    await settle()

    expect(onCommit).toHaveBeenCalledTimes(1)
    expect(onCommit).toHaveBeenCalledWith(1, 'name', 'typed')
    expect(saveRow).toHaveBeenCalledTimes(1)
    expect(saveRow).toHaveBeenCalledWith({ name: 'typed' }, { id: 1, name: 'a' })
    grid.unmount()
  })

  it('keeps text typed into an editor whose row a save renders anew uncommitted after that save', async () => {
    let finish: (saved: Row) => void = () => undefined
    const onCommit = vi.fn()
    const saveRow = vi.fn()
      .mockImplementationOnce(() => new Promise<Row>((resolve) => { finish = resolve }))
      .mockImplementation(() => Promise.resolve())
    const grid = mountGrid([{ id: 1, name: 'a' }], saveRow, onCommit)
    grid.edit.beginEdit(1, 'name')
    grid.edit.commitCell('x') // the save starts and is held
    grid.edit.beginEdit(1, 'name')
    grid.type('xy')
    grid.setRows([{ id: 1, name: 'x' }]) // the saved row is listed
    finish({ id: 1, name: 'x' })
    await settle()

    expect(grid.input()?.value).toBe('xy')
    expect(onCommit).toHaveBeenCalledTimes(1) // the commit of 'x' only
    grid.input()!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    await settle()
    expect(grid.edit.isDirty(1)).toBe(false)
    expect(saveRow).toHaveBeenCalledTimes(1)
    grid.unmount()
  })

  it('replays no text the user removed from an editor whose row a refetch renders anew again', async () => {
    const grid = mountGrid([{ id: 1, name: 'a' }], () => Promise.resolve())
    grid.edit.beginEdit(1, 'name')
    grid.type('typed')
    grid.setRows([{ id: 1, name: 'a' }])
    await settle()
    grid.type('a') // back to the value the cell was opened with
    grid.setRows([{ id: 1, name: 'a' }])
    await settle()

    expect(grid.input()?.value).toBe('a')
    grid.unmount()
  })

  it('keeps unreadable number text in the editor its row\'s re-render opens again', async () => {
    const grid = mountGrid([{ id: 1, name: 'a' }], () => Promise.resolve(), undefined, { name: 'name', label: () => 'name', type: 'number' })
    grid.edit.beginEdit(1, 'name')
    grid.type('1,5x')
    grid.setRows([{ id: 1, name: 'a' }])
    await settle()

    expect(grid.input()?.value).toBe('1,5x')
    grid.unmount()
  })

  it('saves text left in an editor its row\'s save rendered anew when the grid goes after that save', async () => {
    let finish: (saved: Row) => void = () => undefined
    const saveRow = vi.fn()
      .mockImplementationOnce(() => new Promise<Row>((resolve) => { finish = resolve }))
      .mockImplementation(() => Promise.resolve())
    const grid = mountGrid([{ id: 1, name: 'a' }], saveRow)
    grid.edit.beginEdit(1, 'name')
    grid.edit.commitCell('x') // the save starts and is held
    grid.edit.beginEdit(1, 'name')
    grid.type('xy')
    grid.setRows([{ id: 1, name: 'x' }])
    finish({ id: 1, name: 'x' })
    await settle()
    grid.unmount()
    await settle()

    expect(saveRow).toHaveBeenCalledTimes(2)
    expect(saveRow).toHaveBeenLastCalledWith({ name: 'xy' }, expect.objectContaining({ id: 1 }))
  })

  it('saves text left in an editor whose row a refetch rendered anew when the grid goes', async () => {
    const saveRow = vi.fn(() => Promise.resolve())
    const grid = mountGrid([{ id: 1, name: 'a' }], saveRow)
    grid.edit.beginEdit(1, 'name')
    grid.type('typed')
    grid.setRows([{ id: 1, name: 'a' }])
    await settle()
    grid.unmount()
    await settle()

    expect(saveRow).toHaveBeenCalledWith({ name: 'typed' }, { id: 1, name: 'a' })
  })

  for (const opened of [false, true]) {
    it(`saves text typed into a new row's editor that left the list with its create${opened ? ', with the created row opened before the create answers' : ''}`, async () => {
      let finish: (saved: Row) => void = () => undefined
      const saveRow = vi.fn()
        .mockImplementationOnce(() => new Promise<Row>((resolve) => { finish = resolve }))
        .mockImplementation(() => Promise.resolve())
      const grid = mountGrid([{ id: -1, name: '' }], saveRow)
      grid.edit.beginEdit(-1, 'name')
      grid.edit.commitCell('a') // the create starts and is held open
      grid.edit.beginEdit(-1, 'name')
      grid.type('ab')
      grid.setRows([{ id: 7, name: 'a' }]) // the page swaps the new row for the created one
      if (opened) {
        grid.edit.beginEdit(7, 'name') // the user opens it (#1117) and cancels
        grid.edit.cancelCell()
      }
      finish({ id: 7, name: 'a' })
      await settle()

      if (!opened) {
        expect(grid.input()?.value).toBe('ab')
      }
      expect(saveRow).toHaveBeenCalledTimes(2)
      expect(saveRow).toHaveBeenLastCalledWith({ name: 'ab' }, { id: 7, name: 'a' })
      grid.unmount()
    })
  }

  it('keeps text typed after the keystroke that opened an editor whose row a refetch renders anew', async () => {
    const grid = mountGrid([{ id: 1, name: 'a' }], () => Promise.resolve())
    grid.edit.beginEdit(1, 'name', 't') // typing t opened the editor ...
    grid.type('typed') // ... and the user went on
    grid.setRows([{ id: 1, name: 'a' }])
    await settle()

    expect(grid.input()?.value).toBe('typed')
    grid.unmount()
  })

  it('leaves typed text out of a cell the grid has moved to', () => {
    const grid = mountGrid([{ id: 1, name: 'a' }, { id: 2, name: 'b' }], () => Promise.resolve())
    grid.edit.beginEdit(1, 'name')
    grid.type('typed')
    grid.edit.beginEdit(2, 'name') // e.g. a new row opened from a shortcut

    expect(grid.edit.draftValue(2, 'name')).toBe('b')
    grid.unmount()
  })
})

// The worklog lists a created row once its create answers and settles the
// create only after its refetch; the user can save the created row meanwhile.
describe('an edit made during a create, after a newer save of the created row', () => {
  type EndRow = { id: number; name: string; end: string }

  // Starts a create of name B (held), applies duringCreate on the new row, lists
  // the created row, applies onCreated there (each save of it answers at once and
  // lands in the list), then settles the create.
  async function createdAfterNewerSave(duringCreate: (edit: ReturnType<typeof createInlineGridEdit<EndRow>>) => void, onCreated: (edit: ReturnType<typeof createInlineGridEdit<EndRow>>) => void, afterCreate: (edit: ReturnType<typeof createInlineGridEdit<EndRow>>) => void = () => undefined, listedAs?: EndRow, listedLater?: EndRow | null) {
    let finishCreate: (saved: EndRow) => void = () => undefined
    const [rows, setRows] = createSignal<EndRow[]>([{ id: -1, name: 'a', end: '09:00' }])
    const saveRow = vi.fn()
      .mockImplementationOnce(() => new Promise<EndRow>((resolve) => { finishCreate = resolve }))
      .mockImplementation((draft: FormValues, row: EndRow) => {
        const saved = { id: row.id, name: String(draft.name), end: String(draft.end) }
        setRows([saved])

        return Promise.resolve(saved)
      })
    const { edit, dispose } = createRoot((dispose) => ({
      edit: createInlineGridEdit<EndRow>({
        rows,
        fieldFor: (key) => ({ name: key, label: () => key, type: 'text' }),
        isInlineEditable: () => true,
        isNewRow: (row) => row.id <= 0,
        seedDraft: (row) => ({ name: row.name, end: row.end }),
        saveRow,
        invalidFields: () => [],
      }),
      dispose,
    }))
    edit.beginEdit(-1, 'name')
    edit.commitCell('b') // the create starts and is held
    duringCreate(edit)
    const created = { id: 7, name: 'b', end: '09:00' }
    setRows([listedAs ?? created]) // listed before the create settles
    onCreated(edit)
    await settle()
    if (listedLater !== undefined) {
      setRows(listedLater === null ? [] : [listedLater]) // written or gone meanwhile, without a save of the grid
    }
    finishCreate(created)
    await settle()
    afterCreate(edit)
    await settle()
    dispose()

    return saveRow
  }

  it('keeps a newer save of the same field over the edit made during the create', async () => {
    const saveRow = await createdAfterNewerSave((edit) => {
      edit.beginEdit(-1, 'end')
      edit.commitCell('10:00')
    }, (edit) => {
      edit.beginEdit(7, 'end')
      edit.commitCell('11:00')
    })

    expect(saveRow).toHaveBeenCalledTimes(2) // the create and the newer save
    expect(saveRow).toHaveBeenLastCalledWith({ name: 'b', end: '11:00' }, { id: 7, name: 'b', end: '09:00' })
  })

  it('still sends the edit made during the create on a field the newer save left alone', async () => {
    const saveRow = await createdAfterNewerSave((edit) => {
      edit.beginEdit(-1, 'name')
      edit.commitCell('z')
    }, (edit) => {
      edit.beginEdit(7, 'end')
      edit.commitCell('11:00')
    })

    expect(saveRow).toHaveBeenCalledTimes(3)
    expect(saveRow).toHaveBeenLastCalledWith({ name: 'z', end: '11:00' }, { id: 7, name: 'b', end: '11:00' })
  })

  it('sends the edit made during the create when the list holds the created row in another form, with no save in between', async () => {
    // The server leaves some stored values out of a save's answer (a description
    // "0"), so the row built from it differs from the listed one.
    const saveRow = await createdAfterNewerSave((edit) => {
      edit.beginEdit(-1, 'name')
      edit.commitCell('new text')
    }, () => undefined, () => undefined, { id: 7, name: 'b0', end: '09:00' })

    expect(saveRow).toHaveBeenCalledTimes(2)
    expect(saveRow).toHaveBeenLastCalledWith({ name: 'new text', end: '09:00' }, { id: 7, name: 'b', end: '09:00' })
  })

  it('measures a newer save against the row it started from, which the list holds in another form', async () => {
    // The newer save starts from the listed row ("b0"), not from the create's
    // answer ("b"), and changes only the end: the name edited during the create stays.
    const saveRow = await createdAfterNewerSave((edit) => {
      edit.beginEdit(-1, 'name')
      edit.commitCell('z')
    }, (edit) => {
      edit.beginEdit(7, 'end')
      edit.commitCell('11:00')
    }, () => undefined, { id: 7, name: 'b0', end: '09:00' })

    expect(saveRow).toHaveBeenCalledTimes(3)
    expect(saveRow).toHaveBeenLastCalledWith({ name: 'z', end: '11:00' }, { id: 7, name: 'b0', end: '11:00' })
  })

  it('keeps every newer save of the created row over the edit made during the create', async () => {
    // Two saves after the create: the second starts from what the first left, so
    // only both together say which fields were saved after the create.
    const saveRow = await createdAfterNewerSave((edit) => {
      edit.beginEdit(-1, 'end')
      edit.commitCell('10:00')
    }, (edit) => {
      edit.beginEdit(7, 'end')
      edit.commitCell('11:00')
      edit.beginEdit(7, 'name')
      edit.commitCell('c')
    })

    expect(saveRow.mock.calls.slice(1).map(([draft]) => draft)).toEqual([
      { name: 'b', end: '11:00' },
      { name: 'c', end: '11:00' },
    ])
  })

  it('takes a field a newer save changed from the listed row, which can be newer still', async () => {
    // The list can show a later write of that field than the newer save (the
    // worklog's Prolong): the create's follow-up sends none of the older values.
    const saveRow = await createdAfterNewerSave((edit) => {
      edit.beginEdit(-1, 'name')
      edit.commitCell('z')
    }, (edit) => {
      edit.beginEdit(7, 'end')
      edit.commitCell('11:00')
    }, () => undefined, undefined, { id: 7, name: 'b', end: '12:00' })

    expect(saveRow.mock.calls.slice(1).map(([draft]) => draft)).toEqual([
      { name: 'b', end: '11:00' },
      { name: 'z', end: '12:00' },
    ])
  })

  it('takes a field a newer save changed from that save when the list no longer holds the row', async () => {
    const saveRow = await createdAfterNewerSave((edit) => {
      edit.beginEdit(-1, 'name')
      edit.commitCell('z')
    }, (edit) => {
      edit.beginEdit(7, 'end')
      edit.commitCell('11:00')
    }, () => undefined, undefined, null)

    expect(saveRow.mock.calls.slice(1).map(([draft]) => draft)).toEqual([
      { name: 'b', end: '11:00' },
      { name: 'z', end: '11:00' },
    ])
  })

  it('takes no save of the persisted row sent before the create as a newer save', async () => {
    // A holiday moved back to a day it was saved under before re-keys onto an id
    // the grid saved already; only a save sent after this one is newer, not one
    // sent before it that finishes while it runs.
    let finishFirst: (saved: EndRow) => void = () => undefined
    let finishMove: (saved: EndRow) => void = () => undefined
    const [rows, setRows] = createSignal<EndRow[]>([{ id: 7, name: 'x', end: '09:00' }])
    const saveRow = vi.fn()
      .mockImplementationOnce(() => new Promise<EndRow>((resolve) => { finishFirst = resolve }))
      .mockImplementationOnce(() => new Promise<EndRow>((resolve) => { finishMove = resolve }))
      .mockImplementation((draft: FormValues, row: EndRow) => Promise.resolve({ id: row.id, name: String(draft.name), end: String(draft.end) }))
    const { edit, dispose } = createRoot((dispose) => ({
      edit: createInlineGridEdit<EndRow>({
        rows,
        fieldFor: (key) => ({ name: key, label: () => key, type: 'text' }),
        isInlineEditable: () => true,
        seedDraft: (row) => ({ name: row.name, end: row.end }),
        saveRow,
        invalidFields: () => [],
      }),
      dispose,
    }))
    edit.beginEdit(7, 'name')
    edit.commitCell('y') // saved under id 7, held
    setRows([{ id: 8, name: 'y', end: '09:00' }]) // moved away to id 8 meanwhile
    edit.beginEdit(8, 'name')
    edit.commitCell('b') // the move back to id 7 is held
    edit.beginEdit(8, 'end')
    edit.commitCell('10:00') // an edit made during the move
    finishFirst({ id: 7, name: 'y', end: '09:00' })
    await settle()
    const moved = { id: 7, name: 'b', end: '09:00' }
    setRows([moved])
    finishMove(moved)
    await settle()
    dispose()

    expect(saveRow).toHaveBeenLastCalledWith({ name: 'b', end: '10:00' }, moved)
  })

  it('keeps a newer save of the same field when an editor is open on the created row as the create settles', async () => {
    const saveRow = await createdAfterNewerSave((edit) => {
      edit.beginEdit(-1, 'end')
      edit.commitCell('10:00')
    }, (edit) => {
      edit.beginEdit(7, 'end')
      edit.commitCell('11:00')
      edit.beginEdit(7, 'name')
    }, (edit) => {
      edit.commitCell('q')
    })

    expect(saveRow).toHaveBeenLastCalledWith({ name: 'q', end: '11:00' }, { id: 7, name: 'b', end: '11:00' })
  })
})
