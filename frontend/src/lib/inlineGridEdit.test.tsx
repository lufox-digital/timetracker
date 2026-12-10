/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { createRoot, createSignal } from 'solid-js'
import { describe, expect, it, vi } from 'vitest'

import type { FormValues } from '../admin/types'
import { createInlineGridEdit, type InlineGridEditConfig } from './inlineGridEdit'

interface Row {
  id: number
  name: string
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
        fieldFor: () => ({ key: 'name', type: 'text' }) as never,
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
    const saveRow = vi.fn(() => new Promise<void>((resolve) => { release = resolve }))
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
  // What the browser reads: a cancelled beforeunload makes it ask before leaving.
  const unloadAsks = (): boolean => {
    const event = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(event)

    return event.defaultPrevented
  }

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

  it('stops asking when the grid unmounts with a row still unsaved', () => {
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
    expect(unloadAsks()).toBe(false)
  })
})
