/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

// How long the blob URL of a download stays valid. The browser reads it after
// the click returns, and a slow disk or a save dialog can take a while;
// FileSaver.js waits 40 s for the same reason.
export const DOWNLOAD_URL_LIFETIME_MS = 40_000

/**
 * Saves a blob as a file through a link in the page. Firefox follows the click
 * of a link only while the link is in the document, and every browser reads the
 * blob URL after the click returns, so the URL is revoked later, not at once.
 */
export function downloadBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  link.hidden = true
  document.body.append(link)
  try {
    link.click()
  } finally {
    link.remove()
    window.setTimeout(() => URL.revokeObjectURL(url), DOWNLOAD_URL_LIFETIME_MS)
  }
}
