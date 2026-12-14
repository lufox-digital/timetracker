/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { test, expect } from '@playwright/test';
import type { Page } from '@playwright/test';
import { loginAs } from './helpers/auth';
import { hideDebugToolbar } from './helpers/navigation';

/**
 * The display density reaches every control. Both dense steps set one
 * custom property on <html> (--ctl-h: 30px Compact, 26px Ultra-compact) and every
 * control writes its height as var(--ctl-h, <comfort size>). A control that keeps
 * a fixed height, or one whose own rule out-ranks the density, stays at its
 * Comfort size in the dense steps; that is the defect this spec catches.
 *
 * Two checks per page and density:
 *   1. Named representatives of each control type: present, at least 24px tall
 *      (WCAG 2.2 AA 2.5.8) and no taller than the step's ceiling.
 *   2. A sweep over every visible control in the page body, the open dialog and
 *      the sidebar tools: none taller than the ceiling. A new component that
 *      ignores the density fails here without being named.
 * Read-only: the edit dialog is opened and closed without saving.
 */

type Density = 'compact' | 'ultra-compact';
type Layout = 'top' | 'side';

// --ctl-h plus 1px for borders that sit outside a min-height.
const CEILING: Record<Density, number> = { compact: 31, 'ultra-compact': 27 };
const FLOOR = 24;

// Controls that are not single-line controls, or are the inner part of a
// composite control whose outer box is measured.
const SWEEP_SELECTOR = [
  'button', 'select', 'input:not([type=checkbox]):not([type=radio]):not([type=hidden])',
  '[role=combobox]', '[role=option]', '[role=menuitem]', '[role=radio]', '[role=tab]',
  'a.link-button', 'a.action-button', 'a.primary-button', 'label.field-check',
].join(', ');
const SWEEP_EXCLUDE = [
  '.combobox-input', // inside .searchable-select, which is measured
  '.tracking-days-input', // inside .days-combo, which is measured
  '.date-field', // inside .date-field-wrap, which is measured
  '.cell-btn', // Month day cell: its height is the calendar row, not a control size
  '.chip-select .tag', '.tag-remove', // chips inside a combobox
].join(', ');
const SWEEP_SCOPES = 'main, [role=dialog], #sidebar-tools-slot';

async function setPrefs(page: Page, density: Density, layout: Layout): Promise<void> {
  await page.addInitScript(([d, l]) => {
    window.localStorage.setItem('timetracker-density', d);
    window.localStorage.setItem('timetracker-nav-layout', l);
  }, [density, layout] as const);
}

async function open(page: Page, path: string, ready: string): Promise<void> {
  await page.goto(path);
  await page.waitForSelector(ready, { timeout: 15000 });
  await hideDebugToolbar(page).catch(() => undefined);
  await page.evaluate(async () => { await document.fonts?.ready; });
}

async function heightOf(page: Page, selector: string): Promise<number> {
  const box = await page.locator(selector).first().boundingBox();
  expect(box, `${selector} is rendered`).not.toBeNull();

  return Math.round(box!.height * 10) / 10;
}

async function expectRepresentatives(page: Page, density: Density, selectors: string[]): Promise<void> {
  const sizes: Record<string, number> = {};
  for (const selector of selectors) {
    sizes[selector] = await heightOf(page, selector);
  }
  const wrong = Object.entries(sizes).filter(([, h]) => h < FLOOR || h > CEILING[density]);
  expect(wrong, `${density}: controls outside ${FLOOR}–${CEILING[density]}px: ${JSON.stringify(sizes)}`).toEqual([]);
}

async function expectSweep(page: Page, density: Density): Promise<void> {
  const tooTall = await page.evaluate(
    ([sel, exclude, scopes, ceiling]) => {
      const out: string[] = [];
      for (const scope of document.querySelectorAll(scopes)) {
        for (const el of scope.querySelectorAll(sel)) {
          if (el.closest(exclude) !== null || el.closest('textarea') !== null) continue;
          const r = el.getBoundingClientRect();
          if (r.width === 0 || r.height === 0 || getComputedStyle(el).visibility === 'hidden') continue;
          if (r.height > ceiling) {
            const name = el.getAttribute('aria-label') ?? (el.textContent ?? '').trim().slice(0, 30);
            out.push(`${el.tagName.toLowerCase()}.${String(el.className).split(' ').join('.')} "${name}" ${Math.round(r.height)}px`);
          }
        }
      }

      return [...new Set(out)];
    },
    [SWEEP_SELECTOR, SWEEP_EXCLUDE, SWEEP_SCOPES, CEILING[density]] as const,
  );
  expect(tooTall, `${density}: controls taller than ${CEILING[density]}px`).toEqual([]);
}

for (const density of ['compact', 'ultra-compact'] as const) {
  test.describe(`display density: ${density}`, () => {
    test('worklog toolbar and grid, top bar', async ({ page }) => {
      await setPrefs(page, density, 'top');
      await loginAs(page, 'myself');
      await open(page, '/ui/tracking', 'table.tracking-table');
      await expectRepresentatives(page, density, [
        '.tracking-toolbar .primary-button.is-icon',
        '.tracking-toolbar .worklog-tool',
        '.worklog-view-option',
        '.days-combo',
      ]);
      await expectSweep(page, density);

      await page.getByRole('button', { name: /Massen/ }).first().click();
      await page.waitForSelector('[role=dialog] .modal-close', { timeout: 5000 });
      await expectRepresentatives(page, density, ['[role=dialog] .modal-close']);
      await expectSweep(page, density);
      await page.keyboard.press('Escape');

      await page.keyboard.press('Control+k');
      await page.waitForSelector('.command-item', { timeout: 5000 });
      await expectRepresentatives(page, density, ['.command-input', '.command-item']);
      await page.keyboard.press('Escape');

      // The header bar follows the density too.
      await expectRepresentatives(page, density, ['.main-nav-link', '.header-icon-link', '.theme-cycle']);

      // Narrow, the row actions collapse into a kebab menu (opens on hover).
      await page.setViewportSize({ width: 420, height: 760 });
      const kebab = page.locator('.action-menu button[aria-haspopup="menu"]').first();
      await kebab.scrollIntoViewIfNeeded();
      await kebab.hover();
      await page.waitForSelector('.action-menu-pop [role=menuitem]', { timeout: 5000 });
      await expectRepresentatives(page, density, ['.action-menu-pop [role=menuitem]']);
    });

    test('worklog tools in the left sidebar', async ({ page }) => {
      await setPrefs(page, density, 'side');
      await loginAs(page, 'myself');
      await open(page, '/ui/tracking', '#sidebar-tools-slot .worklog-tool');
      await expectRepresentatives(page, density, [
        '#sidebar-tools-slot .primary-button',
        '#sidebar-tools-slot .worklog-tool',
        '#sidebar-tools-slot .worklog-view-option',
        '#sidebar-tools-slot .days-combo',
        // The navigation and the footer controls of the same column.
        '.main-nav-link',
        '.sidebar-collapse',
        '.header-controls .theme-cycle',
        '.badge-logout',
      ]);
      await expectSweep(page, density);
    });

    test('Auswertung filter form and its date picker', async ({ page }) => {
      await setPrefs(page, density, 'top');
      await loginAs(page, 'myself');
      await open(page, '/ui/auswertung', 'section.auswertung .searchable-select');
      await expectRepresentatives(page, density, [
        'section.auswertung .date-field-wrap',
        'section.auswertung .date-field-trigger',
        'section.auswertung .searchable-select',
        // The text field inside the combobox is the target itself (2.5.8 floor).
        'section.auswertung .combobox-input',
        'section.auswertung .field input[type=text]:not(.date-field):not(.combobox-input)',
        'section.auswertung .primary-button',
      ]);
      await expectSweep(page, density);

      await page.locator('section.auswertung .date-field-trigger').first().click();
      await page.waitForSelector('.calendar-day', { timeout: 5000 });
      await expectRepresentatives(page, density, ['.calendar-day', '.calendar-nav']);
      await expectSweep(page, density);
    });

    test('settings sync: a bare checkbox keeps the 24px target', async ({ page }) => {
      await setPrefs(page, density, 'top');
      await loginAs(page, 'myself');
      await open(page, '/ui/settings/sync', 'div.field-check > input[type=checkbox]');
      const bare = await heightOf(page, 'div.field-check > input[type=checkbox]');
      expect(bare, 'a bare checkbox keeps the 24px target').toBeGreaterThanOrEqual(FLOOR);
    });

    test('admin list toolbar and edit dialog', async ({ page }) => {
      await setPrefs(page, density, 'top');
      await loginAs(page, 'myself');
      await open(page, '/ui/admin/customers', '.admin-crud-toolbar');
      await expectRepresentatives(page, density, [
        '.admin-crud-toolbar .primary-button',
        '.admin-crud-toolbar .admin-filter',
        '.admin-crud-toolbar label.field-check',
        '.admin-subnav-link',
        '.data-table .link-button.is-icon',
      ]);
      // The checkbox box sits inside its label, which is the target.
      const box = await heightOf(page, '.admin-crud-toolbar label.field-check input[type=checkbox]');
      expect(box, 'a labelled checkbox box follows the density').toBeLessThan(24);
      await expectSweep(page, density);

      await page.locator('.data-table .link-button.is-icon').first().click();
      await page.waitForSelector('[role=dialog] .stack-form', { timeout: 5000 });
      await expectRepresentatives(page, density, [
        '[role=dialog] .field input[type=text]',
        '[role=dialog] label.field-check',
        '[role=dialog] .primary-button',
        '[role=dialog] .action-button',
      ]);
      // A checkbox beside its label[for] is the target itself: it keeps the floor.
      const bare = await heightOf(page, '[role=dialog] div.field-check > input[type=checkbox]');
      expect(bare, 'a bare checkbox keeps the 24px target').toBeGreaterThanOrEqual(FLOOR);
      await expectSweep(page, density);
    });
  });
}
