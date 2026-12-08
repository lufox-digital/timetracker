/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { test, expect } from '@playwright/test';
import { login } from './helpers/auth';
import { goToAuswertungPage, goToWorklogPage } from './helpers/navigation';

/**
 * A date field with a calendar is named by its label alone (#1091).
 *
 * The calendar trigger is a <button aria-label="Open calendar">. Inside the
 * field's <label> Chromium adds that button's name to the input's name
 * ("Datum von Kalender öffnen"); jsdom does not, so only a real browser shows
 * the defect. The test env renders German (e2e/AGENTS.md); the English label
 * is accepted too. Anchored patterns, so a suffix fails the match.
 */
test.describe('Date field accessible name', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
  });

  test('evaluation filter date fields are named by their label', async ({ page }) => {
    await goToAuswertungPage(page);

    await expect(page.getByRole('textbox', { name: /^(Datum von|From)$/ })).toBeVisible();
    await expect(page.getByRole('textbox', { name: /^(Datum bis|To)$/ })).toBeVisible();
  });

  test('bulk entry date fields are named by their label', async ({ page }) => {
    await goToWorklogPage(page);
    await page.getByRole('button', { name: /^(Massen-Eintragung|Bulk entry)$/ }).click();
    const dialog = page.getByRole('dialog');

    await expect(dialog.getByRole('textbox', { name: /^(Startdatum|Start date)$/ })).toBeVisible();
    await expect(dialog.getByRole('textbox', { name: /^(Enddatum|End date)$/ })).toBeVisible();
  });
});
