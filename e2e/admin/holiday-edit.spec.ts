/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { randomInt } from 'node:crypto';
import { test, expect, Page } from '@playwright/test';
import { login, TEST_USERS } from '../helpers/auth';

/**
 * #1074: an existing holiday can be edited, and the edit dialog's day field
 * offers the calendar picker (#572). The picker is portalled to the body
 * while the dialog is modal, so this checks in a real browser that a click on
 * a day reaches it and fills the field.
 */

const SAVE = /^(Speichern|Save)$/i;
const EDIT = /^(Bearbeiten|Edit): /i;
const OPEN_CALENDAR = /^(Kalender öffnen|Open calendar)$/i;

// A day in March 2031 per run, far from the seed data and from parallel runs.
const day = 1 + randomInt(9);
const original = `2031-03-${String(day).padStart(2, '0')}`;
const moved = `2031-03-${String(day + 10).padStart(2, '0')}`;
const name = `E2E holiday ${Date.now()}`;

async function adminLogin(page: Page): Promise<void> {
  // i.myself is type PL → ROLE_ADMIN.
  await login(page, TEST_USERS.myself.username, TEST_USERS.myself.password);
}

test.beforeAll(async ({ browser }) => {
  const page = await browser.newPage();
  try {
    await adminLogin(page);
    const saved = await page.request.post('/holiday/save', { data: { day: original, name } });
    expect(saved.ok(), `holiday save: ${saved.status()} ${await saved.text()}`).toBe(true);
  } finally {
    await page.close();
  }
});

test.afterAll(async ({ browser }) => {
  const page = await browser.newPage();
  try {
    await adminLogin(page);
    for (const candidate of [original, moved]) {
      await page.request.post('/holiday/delete', { data: { day: candidate } });
    }
  } finally {
    await page.close();
  }
});

test('edits a holiday and moves it with the calendar picker (#1074)', async ({ page }) => {
  await adminLogin(page);
  await page.goto('/ui/admin/holidays');
  const row = page.locator('table.admin-table tbody tr').filter({ hasText: name });
  await expect(row).toBeVisible({ timeout: 15000 });

  await row.getByRole('button', { name: EDIT }).click();
  const dialog = page.getByRole('dialog');
  await expect(dialog).toBeVisible();

  await dialog.getByRole('button', { name: OPEN_CALENDAR }).first().click();
  const target = page.locator(`.date-popover button[data-iso="${moved}"]`);
  await expect(target).toBeVisible();
  await target.click();
  // The day is the dialog's first field.
  await expect(dialog.locator('input').first()).toHaveValue(moved);

  await dialog.getByRole('button', { name: SAVE }).click();
  await expect(dialog).toBeHidden({ timeout: 15000 });
  await expect(row).toContainText(moved, { timeout: 15000 });

  const holidays = (await (await page.request.get('/getAllHolidays')).json()) as { holiday: { day: string; name: string } }[];
  const days = holidays.filter((entry) => entry.holiday.name === name).map((entry) => entry.holiday.day);
  expect(days).toEqual([moved]);
});
