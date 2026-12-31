/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { test, expect } from '@playwright/test';
import { strFromU8, unzipSync } from 'fflate';
import { installFrozenClock } from './helpers/clock';
import * as fs from 'node:fs';
import * as path from 'node:path';

/**
 * The Billing page derives both its default period and the selectable year list
 * from `new Date()` (the page clock). The Controlling export test data lives in
 * January 2026, so this spec freezes to a 2026 date — not the suite-wide
 * 2024-01-15 (E2E_FROZEN_DATE) — so that 2026 is a selectable year and the UI
 * is internally consistent with the data it exports.
 */
const EXPORT_FROZEN_DATE = new Date('2026-01-15T12:00:00');

/**
 * E2E tests for Controlling export functionality.
 *
 * Controlling/Abrechnung "Exportieren" lives in the SolidJS UI
 * (frontend/src/pages/Billing.tsx), served at
 * `/ui/billing` for ROLE_PL / ROLE_ADMIN users. The export is an anchor
 * (`a.primary-button[download]`) whose href is the query-string route
 * `/controlling/export?...`; clicking it triggers the XLSX download.
 *
 * Tests verify that export works correctly when project/customer filters are
 * "all" (0) — i.e. project=0/customer=0 returns all entries rather than
 * filtering for entries with project_id=0.
 */

// Login as a PL user with the frozen clock installed before navigation.
async function loginWithFrozenClock(page: import('@playwright/test').Page, username: string, password: string) {
  await installFrozenClock(page, EXPORT_FROZEN_DATE);

  await page.goto('/login');
  await page.waitForSelector('input[name="_username"]', { timeout: 10000 });
  await page.locator('input[name="_username"]').fill(username);
  await page.locator('input[name="_password"]').fill(password);
  await page.locator('#form-submit').click();
  await expect(page).toHaveURL(/\/ui\//, { timeout: 15000 });
}

/**
 * Reads the first sheet of a workbook: the value of each cell, keyed by its
 * reference ("G3"). The page only lends its XML parser.
 */
async function readFirstSheet(page: import('@playwright/test').Page, file: string): Promise<Record<string, string>> {
  const parts = unzipSync(fs.readFileSync(file));

  return page.evaluate(
    ({ sheet, sharedStrings }) => {
      const parse = (xml: string) => new DOMParser().parseFromString(xml, 'application/xml');
      const texts = [...parse(sharedStrings).querySelectorAll('si')].map((item) => item.textContent ?? '');

      return Object.fromEntries(
        [...parse(sheet).querySelectorAll('c')].map((cell) => {
          const value = cell.querySelector('v')?.textContent ?? '';

          return [cell.getAttribute('r') ?? '', cell.getAttribute('t') === 's' ? texts[Number(value)] : value];
        }),
      );
    },
    {
      sheet: strFromU8(parts['xl/worksheets/sheet1.xml']),
      sharedStrings: strFromU8(parts['xl/sharedStrings.xml']),
    },
  );
}

/** The date of an Excel day number, whose day 25569 is 1970-01-01. */
const excelDate = (serial: string): string => new Date((Number(serial) - 25569) * 86_400_000).toISOString().slice(0, 10);

/** The time of day of an Excel cell, which holds it as a fraction of a day. */
const excelTime = (fraction: string): string => new Date(Math.round(Number(fraction) * 1440) * 60_000).toISOString().slice(11, 16);

test.describe('Controlling Export', () => {
  test('should export entries with all filters set to "all" (no filtering)', async ({ page }) => {
    // Login as PL user who has access to the billing/controlling export
    await loginWithFrozenClock(page, 'i.myself', 'myself123');

    // Navigate to the SolidJS billing page and wait for the export form
    await page.goto('/ui/billing');
    await page.waitForSelector('form.stack-form', { timeout: 15000 });

    // User/Project/Customer default to "all" (0) — they are searchable
    // comboboxes now, left untouched so no filtering is applied. The export test
    // data lives in January 2026, so pin year/month explicitly rather than
    // relying on the page's "current period" defaults (which, under the frozen
    // 2024 clock, would otherwise query an empty period). Year and month remain
    // native <select>s and are the only two left in the form, in DOM order:
    // year, month.
    const selects = page.locator('form.stack-form select');
    await selects.nth(0).selectOption('2026'); // year
    await selects.nth(1).selectOption('1'); // month (1 = January)

    // The export anchor carries the same-origin /controlling/export href,
    // recomputed reactively from the selected filters.
    const exportLink = page.locator('a.primary-button[download]');
    await expect(exportLink).toBeVisible({ timeout: 5000 });

    const href = await exportLink.getAttribute('href');
    console.log(`Export href: ${href}`);
    expect(href).toMatch(/^\/controlling\/export\?/);
    expect(href).toContain('year=2026');
    expect(href).toContain('month=1');

    // Set up download listener before clicking the export anchor
    const downloadPromise = page.waitForEvent('download', { timeout: 30000 });

    await exportLink.click();

    // Wait for download
    const download = await downloadPromise;

    // Verify download is an xlsx file
    const filename = download.suggestedFilename();
    console.log(`Downloaded file: ${filename}`);
    expect(filename).toMatch(/\.xlsx$/);

    // Save to temp location and read the workbook
    const downloadPath = path.join('/tmp', filename);
    await download.saveAs(downloadPath);

    const cells = await readFirstSheet(page, downloadPath);

    // The entries start in row 3, below the total and the headings. Every
    // January 2026 entry of sql/testdata.sql is there, whatever its customer
    // or project, and no entry of another month.
    const rows: string[][] = [];
    for (let row = 3; cells[`A${row}`]; row += 1) {
      rows.push([
        excelDate(cells[`A${row}`]),
        excelTime(cells[`B${row}`]),
        excelTime(cells[`C${row}`]),
        ...['D', 'E', 'F', 'G', 'H', 'J'].map((column) => cells[`${column}${row}`]),
      ]);
    }
    expect(rows).toEqual([
      ['2026-01-15', '09:00', '11:00', 'Dark Net Society', 'Phreaking', 'Hacken', 'Phreaking session', 'PHR-50', 'IMY'],
      ['2026-01-10', '10:30', '12:30', 'Freizeit', 'Frei haben', 'Urlauben', 'Ausruhen', '', 'IMY'],
      ['2026-01-10', '08:00', '10:00', 'Der Bäcker von nebenan', 'Bienenstich', 'Kneten', 'Neuer Bienenstich', 'BS-99', 'IMY'],
      ['2026-01-05', '13:00', '17:00', 'Dark Net Society', 'Server attack', 'Hacken', 'Server hardening 2026', 'SA-100', 'IMY'],
      ['2026-01-05', '09:00', '12:00', 'Der Bäcker von nebenan', 'Lebkuchen', 'Backen', 'Lebkuchen für 2026', 'LK-50', 'IMY'],
    ]);

    // J1 is the total in hours: the sum of end minus start over all rows.
    expect(Number(cells['J1'])).toBeCloseTo(13, 5);
  });

  test('exports all years, for which a month cannot be chosen', async ({ page }) => {
    await loginWithFrozenClock(page, 'i.myself', 'myself123');
    await page.goto('/ui/billing');
    await page.waitForSelector('form.stack-form', { timeout: 15000 });

    await page.getByRole('combobox', { name: 'Jahr', exact: true }).selectOption('0'); // all years
    const month = page.getByRole('combobox', { name: 'Monat', exact: true });
    await expect(month).toBeDisabled();
    await expect(month).toHaveValue('0');

    const exportLink = page.getByRole('link', { name: 'Exportieren', exact: true });
    await expect(exportLink).toHaveAttribute('href', /[?&]year=0&month=0&/);

    const downloadPromise = page.waitForEvent('download', { timeout: 30000 });
    await exportLink.click();
    expect((await downloadPromise).suggestedFilename()).toBe('all-years_all.xlsx');
  });
});
