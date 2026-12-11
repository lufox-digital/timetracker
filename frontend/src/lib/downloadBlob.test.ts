/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { downloadBlob, DOWNLOAD_URL_LIFETIME_MS } from './downloadBlob'

describe('downloadBlob', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:file')
    vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {})
  })
  afterEach(() => {
    vi.useRealTimers()
    vi.restoreAllMocks()
  })

  it('clicks a link that is in the document, then removes it', () => {
    const clicked: { connected: boolean; href: string; download: string }[] = []
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
      clicked.push({ connected: this.isConnected, href: this.getAttribute('href') ?? '', download: this.download })
    })

    downloadBlob(new Blob(['x']), 'export.csv')

    expect(clicked).toEqual([{ connected: true, href: 'blob:file', download: 'export.csv' }])
    expect(document.querySelector('a[href="blob:file"]')).toBeNull()
  })

  it('keeps the blob URL past the click, and revokes it later', () => {
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})

    downloadBlob(new Blob(['x']), 'export.csv')

    expect(URL.revokeObjectURL).not.toHaveBeenCalled()
    vi.advanceTimersByTime(DOWNLOAD_URL_LIFETIME_MS - 1)
    expect(URL.revokeObjectURL).not.toHaveBeenCalled()
    vi.advanceTimersByTime(1)
    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:file')
  })
})
