/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { test, expect, type Locator, type Page } from '@playwright/test';

import { loginIsolated } from './helpers/auth';
import { goToWorklogPage } from './helpers/navigation';
import { cleanupWorklogEntries, clickRowAction, createWorklogEntry, isSaveResponse, openTextEditor, rowByStamp, trackSaves } from './helpers/worklog';

/**
 * #1096: leaving the worklog with an unsaved row. A reload or a closed tab asks
 * first (the browser's own beforeunload prompt), and a save that fails after an
 * in-app navigation is shown on the page the user went to.
 */
// Tab takes a new start without saving the row and opens the end; Escape closes
// that editor, so the edit stays in the row, unsaved.
async function leaveStartUnsaved(page: Page, row: Locator): Promise<void> {
  const start = await openTextEditor(page, row, 'start');
  await start.fill('00:05');
  await page.keyboard.press('Tab');
  await expect(row.locator('td[data-col-key="end"][data-inline-editing] input.inline-editor')).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(row.locator('td[data-col-key="start"]')).toHaveText('00:05');
}

test.describe('Worklog grid — leaving the page with an unsaved row (#1096)', () => {
  test.beforeEach(async ({ page }) => {
    await loginIsolated(page);
    await goToWorklogPage(page);
  });

  test.afterEach(async ({ page }) => {
    await cleanupWorklogEntries(page);
  });

  test('the CSV export with an unsaved row downloads without a leave-page prompt', async ({ page }) => {
    const stamp = await createWorklogEntry(page);
    const row = rowByStamp(page, stamp);
    await leaveStartUnsaved(page, row);
    const dialogs: string[] = [];
    page.on('dialog', (dialog) => { dialogs.push(dialog.type()); void dialog.dismiss(); });

    // The shortcut first, while the focus (and the unsaved edit) is still in the
    // grid; then the toolbar link.
    for (const startExport of [() => page.keyboard.press('Alt+x'), () => page.locator('a[href^="/export/"]').click()]) {
      const download = page.waitForEvent('download', { timeout: 10000 });
      await startExport();
      await download;
    }
    expect(dialogs).toEqual([]);
    await expect(page).toHaveURL(/\/ui\/tracking/);
  });

  test('a reload with an unsaved edit asks before leaving, and a saved row does not', async ({ page }) => {
    const stamp = await createWorklogEntry(page);
    const row = rowByStamp(page, stamp);
    const startCell = row.locator('td[data-col-key="start"]');
    const saves = trackSaves(page);
    await leaveStartUnsaved(page, row);
    await page.waitForLoadState('networkidle');
    expect(saves).toHaveLength(0);

    // The reload is held by the browser's own prompt; staying keeps the edit.
    const reload = page.reload({ timeout: 5000 }).catch(() => undefined);
    const dialog = await page.waitForEvent('dialog', { timeout: 5000 });
    expect(dialog.type()).toBe('beforeunload');
    await dialog.dismiss();
    await reload;
    await expect(startCell).toHaveText('00:05');

    // Saving the row ends the prompt: the next reload goes through without one.
    const saved = page.waitForResponse(isSaveResponse);
    await clickRowAction(row, /^(Speichern|Save)$/);
    await saved;
    await expect(row.getByRole('button', { name: /^(Speichern|Save)$/ })).toHaveCount(0, { timeout: 15000 });
    let dialogs = 0;
    page.on('dialog', (other) => { dialogs += 1; void other.dismiss(); });
    await page.reload();
    await expect(startCell).toHaveText('00:05', { timeout: 15000 });
    expect(dialogs).toBe(0);
  });
});
