/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { test, expect, Page } from '@playwright/test';
import { loginAs } from '../helpers/auth';

/**
 * Number fields read the browser's number notation and say under the field
 * what they recognized. jsdom has no real browser locale, so the locale reading
 * and the echo's accessible description are checked here in Chromium. Nothing
 * is saved: every dialog is cancelled and every inline edit escaped.
 */

const EDIT = /^(Bearbeiten|Edit): /i;

async function openFirstEditDialog(page: Page, path: string) {
  await page.goto(path);
  await page.waitForSelector('section.admin-page');
  await page.getByRole('button', { name: EDIT }).first().click();
  const dialog = page.getByRole('dialog');
  await expect(dialog).toBeVisible();

  return dialog;
}

test.describe('number fields under a German browser', () => {
  test.use({ locale: 'de-DE' });

  test('a contract hours field takes a duration and describes it', async ({ page }) => {
    await loginAs(page, 'myself');
    const dialog = await openFirstEditDialog(page, '/ui/admin/contracts');
    const monday = dialog.getByRole('textbox', { name: /^(Montag|Monday) \(h\)$/ });
    await expect(monday).toHaveAttribute('placeholder', /7:30/);

    await monday.fill('7:30');
    await expect(monday).toHaveAccessibleDescription('= 07:30 h');
    await monday.fill('7,25');
    await expect(monday).toHaveAccessibleDescription('= 07:15 h');
    await monday.fill('7:75');
    await expect(monday).toHaveAccessibleDescription(/7:30, 7h 30m/);
    expect(await monday.evaluate((input: HTMLInputElement) => input.validity.valid)).toBe(false);

    await page.keyboard.press('Escape');
  });

  test('the activity factor reads a point as grouping and echoes it unambiguously', async ({ page }) => {
    await loginAs(page, 'myself');
    const dialog = await openFirstEditDialog(page, '/ui/admin/activities');
    const factor = dialog.locator('input[inputmode="decimal"]');
    await expect(factor).toHaveAttribute('placeholder', /1,5/);

    await factor.fill('1.000');
    await expect(factor).toHaveAccessibleDescription('= 1.000,0');
    await factor.fill('7.5');
    await expect(factor).toHaveAccessibleDescription('= 7,5');

    await page.keyboard.press('Escape');
  });

  test('the inline factor editor echoes the recognized value', async ({ page }) => {
    await loginAs(page, 'myself');
    await page.goto('/ui/admin/activities');
    await page.waitForSelector('section.admin-page');
    const cell = page.locator('td[data-col-key="factor"]').first();
    await cell.click();
    await page.keyboard.press('Enter');
    const editor = cell.locator('input.inline-editor');
    await expect(editor).toBeVisible();

    await editor.fill('0,75');
    await expect(editor).toHaveAccessibleDescription('= 0,75');
    await expect(page.locator('.inline-number-echo')).toBeVisible();
    // Again once the network is idle: a refetch remount would drop the editor.
    await page.waitForLoadState('networkidle');
    await expect(editor).toBeFocused();
    await expect(editor).toHaveValue('0,75');
    await expect(editor).toHaveAccessibleDescription('= 0,75');

    await page.keyboard.press('Escape');
    await expect(editor).toHaveCount(0);
  });

  test('the echo of the last row stays inside the scrolling table', async ({ page }) => {
    await loginAs(page, 'myself');
    await page.goto('/ui/admin/activities');
    await page.waitForSelector('section.admin-page');
    const cell = page.locator('td[data-col-key="factor"]').last();
    await cell.click();
    await page.keyboard.press('Enter');
    const editor = cell.locator('input.inline-editor');
    await editor.fill('1,5');
    const echo = page.locator('.inline-number-echo');
    await expect(echo).toBeVisible();
    // Again once the network is idle: a refetch remount would drop the editor.
    await page.waitForLoadState('networkidle');
    await expect(editor).toBeFocused();
    await expect(echo).toBeVisible();

    // The table's scroll box clips what hangs below its last row.
    const inside = await echo.evaluate((element) => {
      const echoBox = element.getBoundingClientRect();
      const scroller = element.closest('.table-scroll') ?? document.documentElement;
      const box = scroller.getBoundingClientRect();

      return echoBox.top >= box.top && echoBox.bottom <= box.bottom;
    });
    expect(inside).toBe(true);

    await page.keyboard.press('Escape');
  });
});

test.describe('number fields under a Swiss German browser', () => {
  test.use({ locale: 'de-CH' });

  test('the activity factor takes the apostrophe as grouping', async ({ page }) => {
    await loginAs(page, 'myself');
    const dialog = await openFirstEditDialog(page, '/ui/admin/activities');
    const factor = dialog.locator('input[inputmode="decimal"]');

    await factor.fill("1'000");
    await expect(factor).toHaveAccessibleDescription(/^= 1.000\.0$/);
    await factor.fill('7,5');
    await expect(factor).toHaveAccessibleDescription('= 7.5');

    await page.keyboard.press('Escape');
  });
});
