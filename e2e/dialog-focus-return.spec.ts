/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { test, expect, type Page } from '@playwright/test';
import { login } from './helpers/auth';
import { waitForGrid } from './helpers/grid';

/**
 * The command palette (Ctrl+K) and the shortcuts dialog (?) open without a
 * trigger button. Closing them must hand focus back to the element that had it
 * before (WCAG 2.4.3), or to #main-content when there was none. jsdom cannot
 * show this: the focus trap and its return run only in a real browser.
 */

/** A header control that survives every close path: the density toggle. */
const ORIGIN = '#density-toggle';

const activeId = (page: Page): Promise<string> =>
  page.evaluate(() => {
    const el = document.activeElement;

    return el === null || el === document.body ? 'BODY' : (el.id || el.tagName);
  });

/** Focus must land on `id` at once and still sit there once the network is idle. */
async function expectFocusOn(page: Page, id: string): Promise<void> {
  await expect.poll(() => activeId(page)).toBe(id);
  await page.waitForLoadState('networkidle');
  await expect.poll(() => activeId(page)).toBe(id);
}

async function focusOrigin(page: Page): Promise<void> {
  await page.locator(ORIGIN).focus();
  await expect.poll(() => activeId(page)).toBe(ORIGIN.slice(1));
}

async function openPalette(page: Page): Promise<void> {
  await page.keyboard.press('Control+k');
  await expect(page.locator('.command-palette')).toBeVisible();
  await expect.poll(() => page.evaluate(() => document.activeElement?.classList.contains('command-input'))).toBe(true);
}

/** Walk the palette's highlight to a command by keyboard, then run it with Enter. */
async function runPaletteCommand(page: Page, commandId: string): Promise<void> {
  const input = page.locator('.command-input');
  for (let i = 0; i < 40; i += 1) {
    if (await input.getAttribute('aria-activedescendant') === `command-${commandId}`) {
      await page.keyboard.press('Enter');

      return;
    }
    await page.keyboard.press('ArrowDown');
  }
  throw new Error(`command-${commandId} not reachable by ArrowDown`);
}

test.describe('Dialog focus return', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
    await waitForGrid(page);
  });

  test('command palette closed with Escape returns focus to the origin', async ({ page }) => {
    await focusOrigin(page);
    await openPalette(page);
    await page.keyboard.press('Escape');
    await expect(page.locator('.command-palette')).toHaveCount(0);
    await expectFocusOn(page, 'density-toggle');
  });

  test('command palette closed with Ctrl+K returns focus to the origin', async ({ page }) => {
    await focusOrigin(page);
    await openPalette(page);
    await page.keyboard.press('Control+k');
    await expect(page.locator('.command-palette')).toHaveCount(0);
    await expectFocusOn(page, 'density-toggle');
  });

  test('a palette command that stays on the page returns focus to the origin', async ({ page }) => {
    await focusOrigin(page);
    await openPalette(page);
    await runPaletteCommand(page, 'theme');
    await expect(page.locator('.command-palette')).toHaveCount(0);
    await expectFocusOn(page, 'density-toggle');
  });

  test('a palette command that navigates lands focus on the new page region', async ({ page }) => {
    await focusOrigin(page);
    await openPalette(page);
    await runPaletteCommand(page, 'nav-auswertung');
    await expect(page).toHaveURL(/\/ui\/auswertung/);
    await expectFocusOn(page, 'main-content');
  });

  test('shortcuts dialog closed with Escape returns focus to the origin', async ({ page }) => {
    await focusOrigin(page);
    await page.keyboard.press('?');
    await expect(page.locator('.shortcuts-dialog')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.locator('.shortcuts-dialog')).toHaveCount(0);
    await expectFocusOn(page, 'density-toggle');
  });

  test('shortcuts dialog closed with its close button returns focus to the origin', async ({ page }) => {
    await focusOrigin(page);
    await page.keyboard.press('?');
    await expect(page.locator('.shortcuts-dialog')).toBeVisible();
    await page.locator('.shortcuts-dialog-close').focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('.shortcuts-dialog')).toHaveCount(0);
    await expectFocusOn(page, 'density-toggle');
  });

  test('shortcuts dialog closed by a click on the backdrop returns focus to the origin', async ({ page }) => {
    await focusOrigin(page);
    await page.keyboard.press('?');
    await expect(page.locator('.shortcuts-dialog')).toBeVisible();
    // Ark arms its outside-click dismissal after opening; wait for the trap first.
    await expect.poll(() => page.evaluate(() => document.activeElement?.closest('.shortcuts-dialog') !== null)).toBe(true);
    await page.mouse.click(4, 4);
    await expect(page.locator('.shortcuts-dialog')).toHaveCount(0);
    await expectFocusOn(page, 'density-toggle');
  });

  test('palette → shortcuts: focus returns to the origin after the second dialog closes', async ({ page }) => {
    await focusOrigin(page);
    await openPalette(page);
    await runPaletteCommand(page, 'shortcuts');
    await expect(page.locator('.command-palette')).toHaveCount(0);
    await expect(page.locator('.shortcuts-dialog')).toBeVisible();
    // While it is open, focus sits inside the shortcuts dialog, also once the network is idle.
    const inShortcuts = (): Promise<boolean> =>
      page.evaluate(() => document.activeElement?.closest('.shortcuts-dialog') !== null);
    await expect.poll(inShortcuts).toBe(true);
    await page.waitForLoadState('networkidle');
    await expect.poll(inShortcuts).toBe(true);
    await page.keyboard.press('Escape');
    await expect(page.locator('.shortcuts-dialog')).toHaveCount(0);
    await expectFocusOn(page, 'density-toggle');
  });

  test('a page control as origin gets focus back', async ({ page }) => {
    const add = page.locator('#main-content [data-keyboard-add]');
    await add.focus();
    const onAdd = (): Promise<boolean> =>
      page.evaluate(() => document.activeElement?.matches('#main-content [data-keyboard-add]') === true);
    await expect.poll(onAdd).toBe(true);
    await page.keyboard.press('?');
    await expect(page.locator('.shortcuts-dialog')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.locator('.shortcuts-dialog')).toHaveCount(0);
    await expect.poll(onAdd).toBe(true);
    await page.waitForLoadState('networkidle');
    await expect.poll(onAdd).toBe(true);
  });

  test('an origin removed while the palette is open falls back to #main-content', async ({ page }) => {
    await page.evaluate(() => {
      const button = document.createElement('button');
      button.id = 'e2e-transient-origin';
      button.textContent = 'transient';
      document.body.append(button);
      button.focus();
    });
    await expect.poll(() => activeId(page)).toBe('e2e-transient-origin');
    await openPalette(page);
    await page.evaluate(() => document.getElementById('e2e-transient-origin')?.remove());
    await page.keyboard.press('Escape');
    await expect(page.locator('.command-palette')).toHaveCount(0);
    await expectFocusOn(page, 'main-content');
  });

  test('opened from <body>, closing lands focus on #main-content', async ({ page }) => {
    await page.evaluate(() => (document.activeElement as HTMLElement | null)?.blur());
    await expect.poll(() => activeId(page)).toBe('BODY');
    await openPalette(page);
    await page.keyboard.press('Escape');
    await expect(page.locator('.command-palette')).toHaveCount(0);
    await expectFocusOn(page, 'main-content');
  });
});
