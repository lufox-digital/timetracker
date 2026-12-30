/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { test, expect, type Locator, type Page } from '@playwright/test';
import { loginIsolated } from './helpers/auth';
import { goToWorklogPage } from './helpers/navigation';
import { cleanupWorklogEntries, createWorklogEntry, openTextEditor, pickFirstOption, pickOptionByText, rowByStamp, clickRowAction, SEEDED_BOOKABLE_CUSTOMER } from './helpers/worklog';

/**
 * End-to-end coverage of the SolidJS Worklog CRUD journey (create / edit / save /
 * delete / prolong), which previously had only read-only e2e tests. The grid runs
 * in German on the e2e stack, so all control matchers are locale-tolerant. Entries
 * are created per-test (see helpers/worklog) since the seed data predates the
 * default day range.
 */

// Accept either a Playwright Request (from page.on('request')) or a Response (from
// waitForResponse): a Request exposes method() directly; a Response only via request().
type HttpLike = { url(): string; method(): string } | { url(): string; request(): { method(): string } };
const reqMethod = (r: HttpLike): string => ('method' in r ? r.method() : r.request().method());
const isSave = (r: HttpLike): boolean =>
  /\/tracking\/save$/.test(r.url()) && reqMethod(r) === 'POST';
const isDelete = (r: HttpLike): boolean =>
  /\/tracking\/delete$/.test(r.url()) && reqMethod(r) === 'POST';

const createEntry = createWorklogEntry;

test.describe('Worklog CRUD', () => {
  test.beforeEach(async ({ page }) => {
    await loginIsolated(page);
    await goToWorklogPage(page);
  });

  test.afterEach(async ({ page }) => {
    await cleanupWorklogEntries(page);
  });

  test('create → edit → delete journey, with a polite save announcement', async ({ page }) => {
    const stamp = await createEntry(page);

    // The successful create is announced into the worklog's polite live region
    // (the only confirmation an AT user gets that the row persisted). Scoped to
    // the section — the shared header also carries a role=status user badge.
    await expect(page.locator('section.tracking [role="status"]')).toHaveText(/saved|gespeichert/i);

    // EDIT: change the description; a complete row auto-saves on commit.
    const edited = `${stamp}-edited`;
    const editor = await openTextEditor(page, rowByStamp(page, stamp), 'description');
    const resaved = page.waitForResponse(isSave);
    await editor.fill(edited);
    await page.keyboard.press('Enter');
    await resaved;
    await expect(page.getByRole('gridcell', { name: edited })).toBeVisible();

    // DELETE: the trash icon opens an accessible confirmation dialog (no native
    // window.confirm); confirming there triggers the form-encoded delete.
    await clickRowAction(rowByStamp(page, edited), /^(Delete|Löschen)$/i);
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    const deleted = page.waitForResponse(isDelete);
    await dialog.getByRole('button', { name: /^(Delete|Löschen)$/i }).click();
    await deleted;
    await expect(page.getByRole('gridcell', { name: edited })).toHaveCount(0);
  });

  test('cancelling the delete dialog is non-destructive', async ({ page }) => {
    const stamp = await createEntry(page);
    let deleteFired = false;
    page.on('request', (r) => { if (isDelete(r)) deleteFired = true; });

    await clickRowAction(rowByStamp(page, stamp), /^(Delete|Löschen)$/i);
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    await dialog.getByRole('button', { name: /^(Cancel|Abbrechen)$/i }).click();
    await expect(dialog).toBeHidden();

    expect(deleteFired).toBe(false);
    await expect(page.getByRole('gridcell', { name: stamp })).toBeVisible();
  });

  test('Prolong posts the entry with a now end-time', async ({ page }) => {
    const stamp = await createEntry(page);
    const saved = page.waitForResponse(isSave);
    await clickRowAction(rowByStamp(page, stamp), /Prolong|Verlängern/i);
    const response = await saved;
    expect(response.request().method()).toBe('POST');
  });

  test('a worklog the ticket system did not take is told until a later save has nothing to tell (#1251)', async ({ page }) => {
    // The stack has no ticket system that books time, so the notice is added to
    // the real answer of one save.
    const stamp = await createEntry(page);
    await page.route('**/tracking/save', async (route) => {
      const response = await route.fetch();
      const body = await response.json() as { result: { id: number } };
      await route.fulfill({ response, json: { ...body, worklogNotBooked: [{ entryId: body.result.id, reason: 'ticket_not_found', ticket: 'ABC-999', ticketSystemId: 3, ticketSystemName: 'Acme Jira' }] } });
    }, { times: 1 });
    const notice = page.locator('.worklog-not-booked-notice');
    const text = /(no worklog was booked: Acme Jira has no ticket ABC-999|kein Worklog gebucht: In Acme Jira gibt es das Ticket ABC-999 nicht)/;
    const saveDescription = async (description: string): Promise<void> => {
      const editor = await openTextEditor(page, rowByStamp(page, stamp), 'description');
      const refetched = page.waitForResponse(/\/getData\/days\//);
      await editor.fill(description);
      await page.keyboard.press('Enter');
      await refetched;
      await expect(page.getByRole('gridcell', { name: description, exact: true })).toBeVisible();
    };

    await saveDescription(`${stamp}-missing`);
    await expect(notice).toHaveText(text);
    await expect(page.locator('section.tracking [role="status"]')).toHaveText(text);

    await saveDescription(`${stamp}-booked`);
    await expect(notice).toHaveCount(0);
  });

  test('Continue clones a saved row into a fresh editable draft', async ({ page }) => {
    const stamp = await createEntry(page);
    await clickRowAction(rowByStamp(page, stamp), /Continue|Fortsetzen/i);

    // A new, unsaved draft row appears at the top, opened for editing.
    await expect(page.locator('tr.tracking-row.is-new')).toHaveCount(1);
    await expect(page.locator('td[data-inline-editing] input.inline-editor')).toBeVisible();
  });

  test('changing the days range refetches, and the CSV export anchor matches it', async ({ page }) => {
    const refetched = page.waitForResponse((r) => /\/getData\/days\/35\b/.test(r.url()));
    // The day range is a freetext combobox now: type a value and commit on blur,
    // which fires the native change handler (applyDays).
    const days = page.locator('.tracking-days-input');
    await days.fill('35');
    await days.blur();
    await refetched;

    await expect(page.getByRole('link', { name: /Export CSV|CSV-Export/i })).toHaveAttribute('href', '/export/35');
  });

  test('a relation cell edits via a filterable combobox, without reflow, and Escape cancels', async ({ page }) => {
    const stamp = await createEntry(page);
    // Read mode: the worklog renders a relation as PLAIN TEXT. The chip is the
    // admin grids' treatment, where a row is a record; repeated down two dozen
    // worklog lines the same handful of labels in bordered pills was noise (design
    // review, Befund 3 — see frontend/AGENTS.md). The chip editor is still what
    // opens below.
    const cell = rowByStamp(page, stamp).locator('td[data-col-key="customer"]');
    await expect(cell.locator('.relation-text')).toHaveCount(1);
    await expect(cell.locator('.inline-tags .tag')).toHaveCount(0);
    const original = ((await cell.locator('.relation-text').textContent()) ?? '').trim();
    const before = await cell.boundingBox();

    // Edit mode: a combobox opens with a filter input and an option list.
    await cell.focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('.combobox-input')).toBeVisible();
    await expect(page.locator('.combobox-content .combobox-item').first()).toBeVisible({ timeout: 8000 });

    // The single-select editor overlays the cell — opening it must not widen the
    // column (the no-reflow contract the native-select editor used to uphold). Wait
    // for the cell to settle into edit mode before measuring, so a transient re-render
    // during the combobox open doesn't yield a null box.
    await expect(cell).toHaveAttribute('data-inline-editing', '');
    const during = await cell.boundingBox();
    expect(Math.abs(during!.width - before!.width)).toBeLessThanOrEqual(1);

    // Escape cancels: the editor closes, the value is unchanged, and nothing is saved.
    let saveFired = false;
    page.on('request', (r) => { if (isSave(r)) saveFired = true; });
    await page.keyboard.press('Escape');
    await expect(page.locator('td[data-inline-editing]')).toHaveCount(0);
    await expect(cell.locator('.relation-text')).toHaveCount(1);
    await expect(cell.locator('.relation-text')).toHaveText(original);
    expect(saveFired).toBe(false);
  });

  // A new row with start, end and description, whose create the last relation
  // starts and the route holds until releaseCreate; the saves the page sends
  // are recorded, creates (no id) apart from updates.
  async function newRowWithHeldCreate(page: Page, stamp: string): Promise<{ fresh: Locator; creates: unknown[]; updates: unknown[]; releaseCreate: () => void }> {
    await page.getByRole('button', { name: /Add entry|Eintrag hinzufügen/i }).click();
    const fresh = page.locator('tr.tracking-row.is-new').first();
    await expect(fresh).toBeVisible();
    await page.keyboard.press('Escape');
    for (const [colKey, value] of [['start', '00:00'], ['end', '00:15'], ['description', stamp]] as const) {
      const editor = await openTextEditor(page, fresh, colKey);
      await editor.fill(value);
      await page.keyboard.press('Enter');
    }
    const creates: unknown[] = [];
    const updates: unknown[] = [];
    page.on('request', (request) => {
      if (isSave(request)) {
        const body = request.postDataJSON() as { id?: number };
        (Number(body.id ?? 0) > 0 ? updates : creates).push(body);
      }
    });
    let releaseCreate: () => void = () => undefined;
    const createHeld = new Promise<void>((resolve) => { releaseCreate = resolve; });
    await page.route('**/tracking/save', async (route) => { await createHeld; await route.continue(); }, { times: 1 });
    await pickOptionByText(page, fresh, 'customer', SEEDED_BOOKABLE_CUSTOMER);
    await pickFirstOption(page, fresh, 'project');
    await pickFirstOption(page, fresh, 'activity');
    await expect.poll(() => creates.length).toBe(1);

    return { fresh, creates, updates, releaseCreate };
  }

  test('an edit made during a create lands on the created entry once, also when the created row is opened before the refetch (#1117)', async ({ page }) => {
    // The worklog lists a created row as soon as its create answers, before the
    // refetch after it is done. An edit made to the new row while the create was
    // out must update that entry, never post the new row a second time.
    const stamp = `e2e-${Date.now()}`;
    const { fresh, creates, releaseCreate } = await newRowWithHeldCreate(page, stamp);
    let releaseRefetch: () => void = () => undefined;
    const refetchHeld = new Promise<void>((resolve) => { releaseRefetch = resolve; });
    const description = await openTextEditor(page, fresh, 'description');
    await description.fill(`${stamp}-edited`);
    await page.keyboard.press('Enter');

    // The create answers; the refetch it starts is held, and the user opens a
    // cell of the created row the list already shows.
    await page.route(/\/getData\/days\//, async (route) => { await refetchHeld; await route.continue(); }, { times: 1 });
    releaseCreate();
    const created = page.locator('tr.tracking-row:not(.is-new)').filter({ hasText: stamp });
    await expect(created).toHaveCount(1, { timeout: 15000 });
    const start = await openTextEditor(page, created, 'start');
    await start.fill('00:05');
    await page.keyboard.press('Tab'); // takes the new start, keeps the row open, saves nothing yet
    await expect(created.locator('td[data-col-key="end"][data-inline-editing] input.inline-editor')).toBeFocused();
    const refetched = page.waitForResponse(/\/getData\/days\//);
    const updated = page.waitForResponse((response) => {
      if (!isSave(response)) {
        return false;
      }
      const body = response.request().postDataJSON() as { id?: number; start?: string; description?: string };

      return Number(body.id ?? 0) > 0 && body.start === '00:05' && body.description === `${stamp}-edited`;
    });
    releaseRefetch();
    await refetched;

    // The refetch renders the created row anew, which ends the edit in its end
    // cell (Chromium commits the editor as it goes): the row is saved with both
    // edits, on the created entry.
    expect((await updated).ok()).toBe(true);
    expect(creates).toHaveLength(1);
    await page.reload();
    const rows = page.locator('tr.tracking-row').filter({ hasText: stamp });
    await expect(rows).toHaveCount(1, { timeout: 15000 });
    await expect(rows.locator('td[data-col-key="start"]')).toHaveText('00:05');
    await expect(rows.locator('td[data-col-key="description"]')).toHaveText(`${stamp}-edited`);
  });
  test('text typed into an editor of a saved row while its save runs is kept when the row renders anew (#1122)', async ({ page }) => {
    // The save hands the grid a new object for the row, which renders it anew.
    // Firefox and WebKit fire no blur on the editor that goes with it.
    const stamp = await createEntry(page);
    const row = rowByStamp(page, stamp);
    const saves: { start?: string; description?: string }[] = [];
    page.on('request', (request) => {
      if (isSave(request)) {
        saves.push(request.postDataJSON() as { start?: string; description?: string });
      }
    });
    let releaseSave: () => void = () => undefined;
    const saveHeld = new Promise<void>((resolve) => { releaseSave = resolve; });
    await page.route('**/tracking/save', async (route) => { await saveHeld; await route.continue(); }, { times: 1 });
    const description = await openTextEditor(page, row, 'description');
    await description.fill(`${stamp}-edited`);
    await page.keyboard.press('Enter'); // the save starts and is held
    await expect.poll(() => saves.length).toBe(1);
    const start = await openTextEditor(page, rowByStamp(page, `${stamp}-edited`), 'start');
    await start.fill('00:05'); // no Enter
    const answered = page.waitForResponse((response) => isSave(response.request()));
    const startSaved = page.waitForResponse((response) => isSave(response) && (response.request().postDataJSON() as { start?: string }).start === '00:05');
    releaseSave();
    await answered;
    // Chromium commits the text as the editor goes; Firefox and WebKit show it
    // in the editor the row opens again, uncommitted, until the user leaves it.
    await page.waitForLoadState('networkidle');
    await page.evaluate(() => { (document.activeElement as HTMLElement | null)?.blur(); });

    await expect.poll(() => saves.at(-1), { timeout: 15000 }).toMatchObject({ start: '00:05', description: `${stamp}-edited` });
    expect((await startSaved).ok()).toBe(true);
  });

  // The worklog removes the new row as its create answers, before the refetch.
  // Chromium blurs the removed editor, which commits its text; Firefox and
  // WebKit fire no event, so the text has to survive the re-key without it, and
  // the editor that follows the row must not pull the focus back from a control
  // the user went to meanwhile (#1122).
  test('text typed into a new row\'s open editor while its create runs is saved on the created entry (#1122)', async ({ page }) => {
    const stamp = `e2e-${Date.now()}`;
    const { fresh, creates, updates, releaseCreate } = await newRowWithHeldCreate(page, stamp);
    const description = await openTextEditor(page, fresh, 'description');
    await description.fill(`${stamp}-typed`); // no Enter: the text is still in the editor
    releaseCreate();
    await expect(page.locator('tr.tracking-row.is-new')).toHaveCount(0, { timeout: 15000 });
    await page.waitForLoadState('networkidle');

    expect(creates).toHaveLength(1);
    await expect.poll(() => updates.at(-1), { timeout: 15000 }).toMatchObject({ description: `${stamp}-typed` });
    await page.keyboard.press('Escape');
    await page.waitForLoadState('networkidle');
    await page.reload();
    const rows = page.locator('tr.tracking-row').filter({ hasText: stamp });
    await expect(rows).toHaveCount(1, { timeout: 15000 });
    await expect(rows.locator('td[data-col-key="description"]')).toHaveText(`${stamp}-typed`);
  });

  for (const target of ['the days field', 'a cell of another row'] as const) {
    test(`an editor open on a new row does not take the focus back from ${target} when the create answers (#1122)`, async ({ page }) => {
      const other = target === 'a cell of another row' ? await createEntry(page) : '';
      const stamp = `e2e-${Date.now()}`;
      const { fresh, creates, updates, releaseCreate } = await newRowWithHeldCreate(page, stamp);
      const description = await openTextEditor(page, fresh, 'description');
      await description.fill(`${stamp}-typed`);
      let releaseRefetch: () => void = () => undefined;
      const refetchHeld = new Promise<void>((resolve) => { releaseRefetch = resolve; });
      await page.route(/\/getData\/days\//, async (route) => { await refetchHeld; await route.continue(); }, { times: 1 });
      releaseCreate();
      // The new row leaves the list with its editor; the user goes elsewhere.
      await expect(page.locator('tr.tracking-row.is-new')).toHaveCount(0, { timeout: 15000 });
      const moved = target === 'the days field'
        ? page.locator('#tracking-days-input')
        : rowByStamp(page, other).locator('td[data-col-key="start"]');
      await moved.click();
      await expect(moved).toBeFocused();
      releaseRefetch();
      // The create settles once its refetch is done; its follow-up saves the text.
      await expect.poll(() => updates.at(-1), { timeout: 15000 }).toMatchObject({ description: `${stamp}-typed` });

      await expect(moved).toBeFocused();
      await expect(page.locator('td[data-inline-editing]')).toHaveCount(0);
      await page.waitForLoadState('networkidle');
      await expect(moved).toBeFocused();
      await expect(page.locator('td[data-inline-editing]')).toHaveCount(0);
      expect(creates).toHaveLength(1);
    });
  }
});
