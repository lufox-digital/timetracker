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
// The seeded project books tickets with the prefix FH only, so the server
// refuses XX-1. Tab takes it without saving; Escape closes the customer editor
// Tab opened, leaving the edit unsaved in the row.
async function leaveRefusedTicket(page: Page, row: Locator): Promise<void> {
  const ticket = await openTextEditor(page, row, 'ticket');
  await ticket.fill('XX-1');
  await page.keyboard.press('Tab');
  await expect(page.locator('.combobox-input').first()).toBeVisible({ timeout: 8000 });
  await page.keyboard.press('Escape');
  await expect(page.locator('.combobox-input')).toHaveCount(0);
}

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

  test('discarding an unsaved edit restores the row at the first click and saves nothing', async ({ page }) => {
    const stamp = await createWorklogEntry(page);
    const row = rowByStamp(page, stamp);
    const startCell = row.locator('td[data-col-key="start"]');
    const before = (await startCell.innerText()).trim();
    await leaveStartUnsaved(page, row);
    const saves = trackSaves(page);

    // The click moves focus out of the row's cell: that must not save the edit
    // the button is there to throw away.
    await row.getByRole('button', { name: /^(Änderungen verwerfen|Discard changes)$/ }).click();

    await expect(startCell).toHaveText(before);
    await page.waitForLoadState('networkidle');
    expect(saves).toHaveLength(0);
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

  test('a save that fails after navigating away is shown on the next page', async ({ page }) => {
    const stamp = await createWorklogEntry(page);
    const row = rowByStamp(page, stamp);

    await leaveRefusedTicket(page, row);

    const refused = page.waitForResponse((r) => r.url().endsWith('/tracking/save') && r.status() === 400);
    await page.getByRole('navigation', { name: /Hauptnavigation|Main navigation/i }).getByRole('link', { name: /Übersicht|Overview/i }).click();
    await expect(page).toHaveURL(/\/ui\/month/);
    await refused;

    const notice = page.getByRole('alert').filter({ hasText: stamp });
    await expect(notice).toBeVisible({ timeout: 15000 });
    await expect(notice).toContainText(/nicht gespeichert|not saved/);
    // The server's own reason, not the generic load error.
    await expect(notice).not.toContainText(/konnten nicht geladen|Could not load/);

    await page.getByRole('button', { name: /Ausblenden|Dismiss/i }).click();
    await expect(notice).toHaveCount(0);
  });

  test('an incomplete new row is not posted on leaving, and the notice names its missing fields', async ({ page }) => {
    await page.getByRole('button', { name: /^(Eintrag hinzufügen|Add entry)$/ }).click();
    const row = page.locator('tr.tracking-row.is-new').first();
    await expect(row).toBeVisible();
    await page.keyboard.press('Escape');
    const stamp = `e2e-incomplete-${Date.now()}`;
    const description = await openTextEditor(page, row, 'description');
    await description.fill(stamp);
    await page.keyboard.press('Enter');
    await expect(row.locator('td[data-col-key="description"]')).toContainText(stamp);

    const saves: string[] = [];
    page.on('request', (request) => { if (request.url().endsWith('/tracking/save')) saves.push(request.method()); });
    await page.getByRole('navigation', { name: /Hauptnavigation|Main navigation/i }).getByRole('link', { name: /Übersicht|Overview/i }).click();
    await expect(page).toHaveURL(/\/ui\/month/);

    const notice = page.getByRole('alert').filter({ hasText: stamp });
    await expect(notice).toBeVisible({ timeout: 15000 });
    await expect(notice).toContainText(/Es fehlen Angaben zu: Kunde, Projekt und Tätigkeit|Missing: customer, project and activity/i);
    await page.waitForLoadState('networkidle');
    expect(saves).toEqual([]);
  });

  test('a reload while text is typed into an open editor asks before leaving', async ({ page }) => {
    const stamp = await createWorklogEntry(page);
    const row = rowByStamp(page, stamp);
    const description = await openTextEditor(page, row, 'description');
    await description.fill(`${stamp} typed, not committed`);

    const reload = page.reload({ timeout: 5000 }).catch(() => undefined);
    const dialog = await page.waitForEvent('dialog', { timeout: 5000 });
    expect(dialog.type()).toBe('beforeunload');
    await dialog.dismiss();
    await reload;
    await expect(description).toHaveValue(`${stamp} typed, not committed`);
  });

  test('an untouched new row stays clean while the clock moves its suggested end', async ({ page }) => {
    // The suggested end of a today row follows the wall clock (rounded to five
    // minutes), so the row's seed changes while the row sits there untouched.
    const today = new Date();
    await page.clock.install({ time: new Date(today.getFullYear(), today.getMonth(), today.getDate(), 11, 21) });
    await page.goto('/ui/tracking');
    await page.waitForSelector('table.tracking-table');
    await createWorklogEntry(page); // ends 00:15, so the new row starts there
    await page.getByRole('button', { name: /^(Eintrag hinzufügen|Add entry)$/ }).click();
    await expect(page.locator('tr.tracking-row.is-new')).toBeVisible();
    await page.clock.fastForward('03:00'); // 11:24: the suggested end moves to 11:25

    const saves: string[] = [];
    page.on('request', (request) => { if (request.url().endsWith('/tracking/save')) saves.push(request.method()); });
    await page.getByRole('navigation', { name: /Hauptnavigation|Main navigation/i }).getByRole('link', { name: /Übersicht|Overview/i }).click();
    await expect(page).toHaveURL(/\/ui\/month/);
    await page.waitForLoadState('networkidle');
    await expect(page.locator('.grid-leave-notice')).toHaveCount(0);
    expect(saves).toEqual([]);
  });

  test('the notice reaches a modal page opened from the worklog', async ({ page }) => {
    const stamp = await createWorklogEntry(page);
    const row = rowByStamp(page, stamp);
    await leaveRefusedTicket(page, row);

    // Help opens as a dialog over the page; the dialog hides the rest of the
    // page from assistive technology, so the notice must be inside it.
    await page.locator('a.header-icon-link[data-nav="help"]').click();
    await page.getByRole('link', { name: /Vollständige Hilfe|Full help/ }).click();
    await expect(page).toHaveURL(/\/ui\/help/);
    const dialog = page.getByRole('dialog');
    const notice = dialog.getByRole('alert').filter({ hasText: stamp });
    await expect(notice).toBeVisible({ timeout: 15000 });
    await dialog.getByRole('button', { name: /Ausblenden|Dismiss/ }).click();
    await expect(notice).toHaveCount(0);
    await expect(dialog).toBeVisible();
    expect(await dialog.evaluate((el) => el.contains(document.activeElement))).toBe(true);
  });

  test('a CSV export with an expired session shows the re-login, not a saved login page', async ({ page, context }) => {
    await context.clearCookies(); // the session is gone, e.g. logged out in another tab
    const downloads: string[] = [];
    page.on('download', (download) => { downloads.push(download.suggestedFilename()); });
    await page.locator('a[href^="/export/"]').click();
    await expect(page.locator('.session-card')).toBeVisible({ timeout: 10000 });
    expect(downloads).toEqual([]);
  });

  for (const leave of ['Alt+2', 'Back'] as const) {
    test(`text typed into an open editor is saved once when leaving with ${leave}`, async ({ page }) => {
      if (leave === 'Back') {
        // Back needs a page in the history to return to.
        await page.getByRole('navigation', { name: /Hauptnavigation|Main navigation/i }).getByRole('link', { name: /Übersicht|Overview/i }).click();
        await expect(page).toHaveURL(/\/ui\/month/);
        await goToWorklogPage(page);
      }
      const stamp = await createWorklogEntry(page);
      const row = rowByStamp(page, stamp);
      const saves = trackSaves(page);
      const description = await openTextEditor(page, row, 'description');
      await description.fill(`${stamp} typed`);

      if (leave === 'Back') {
        await page.goBack();
      } else {
        await page.keyboard.press('Alt+2');
      }
      await expect(page).not.toHaveURL(/\/ui\/tracking/);
      await page.waitForLoadState('networkidle');
      expect(saves).toHaveLength(1);
      await expect(page.locator('.grid-leave-notice')).toHaveCount(0);

      await goToWorklogPage(page);
      await expect(rowByStamp(page, stamp).locator('td[data-col-key="description"]')).toHaveText(`${stamp} typed`);
    });
  }

  test('a complete new row with text in its open editor is saved once when leaving', async ({ page }) => {
    const stamp = await createWorklogEntry(page);
    // Continue copies the entry into a complete new row and opens its description.
    await clickRowAction(rowByStamp(page, stamp), /^(Fortsetzen|Continue)$/);
    const fresh = page.locator('tr.tracking-row.is-new').first();
    const description = fresh.locator('td[data-col-key="description"] input.inline-editor');
    await expect(description).toBeFocused();
    const saves = trackSaves(page);
    await description.fill(`${stamp}-continued`);

    await page.keyboard.press('Alt+2');
    await expect(page).not.toHaveURL(/\/ui\/tracking/);
    await page.waitForLoadState('networkidle');
    expect(saves).toHaveLength(1);

    await goToWorklogPage(page);
    await expect(page.locator('tr.tracking-row').filter({ hasText: `${stamp}-continued` })).toHaveCount(1);
  });
});
