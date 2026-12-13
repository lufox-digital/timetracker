/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import AxeBuilder from '@axe-core/playwright';
import { test, expect } from '@playwright/test';
import type { Page } from '@playwright/test';
import { loginAs, loginIsolated } from './helpers/auth';
import { goToWorklogPage, goToAuswertungPage, goToAdminPage, hideDebugToolbar } from './helpers/navigation';
import { cleanupWorklogEntries, clickRowAction, createWorklogEntry, rowByStamp } from './helpers/worklog';

/**
 * First real-browser accessibility gate for the SolidJS UI: axe-core (WCAG 2.0/2.1/2.2
 * A + AA) against the key pages and the delete dialog, in the light and the dark
 * colour scheme, asserting zero serious/critical violations.
 * Until now a11y stopped at jsdom vitest-axe component tests, which can't catch
 * computed-contrast, focus-order or live-region issues that only exist once the
 * page is actually rendered and styled in a browser.
 *
 * Each test navigates with the existing goTo* helpers (which already
 * waitForSelector on the page's settled marker) BEFORE analyzing — no fixed
 * sleeps. Only the delete-dialog scan writes: it creates one entry and removes it.
 */

/**
 * Run axe against `page`, optionally scoped to `scopeSelector`, and assert no
 * serious/critical WCAG-A/AA violations. We exclude two regions that are not part
 * of the shipped SolidJS code:
 *   - .sf-toolbar: the Symfony web debug toolbar APP_ENV=test injects; not shipped.
 * Moderate/minor violations are intentionally not asserted on (this is a serious/
 * critical gate); the JSON summary is attached to the failure message so a real
 * regression names the rule, impact and node count.
 */
async function expectNoSeriousA11y(page: Page, scopeSelector?: string): Promise<void> {
  await hideDebugToolbar(page).catch(() => undefined); // APP_ENV=test injects .sf-toolbar
  // Wait out any in-flight worklog refetch: `.tracking-table.is-fetching` dims its
  // rows (opacity transition), a transient state that must not be sampled by the
  // scan. Scoped to the tracking table (not a bare `.is-fetching`) so unrelated
  // components can't make this wait; bounded and best-effort — resolves immediately
  // on pages without a fetching table.
  await page
    .waitForFunction(() => document.querySelectorAll('.tracking-table.is-fetching').length === 0, undefined, { timeout: 3000 })
    .catch(() => undefined);
  // Stabilise the render before scanning. Two intermittent sources of a phantom
  // colour-contrast failure on the worklog table's sticky header:
  //   1. Web fonts still swapping — wait for document.fonts.ready.
  //   2. The grid auto-focuses a row, which can scroll a body row UNDER the
  //      position:sticky <th>; axe mis-samples an overlapping sticky element's
  //      background (reporting a composite colour that isn't in the CSS), so
  //      reset every scroll container (and the window) to the top, where the
  //      header overlaps nothing.
  // Then settle two animation frames so the scan sees a fully painted, stable DOM.
  await page.evaluate(async () => {
    await document.fonts?.ready; // no-op if the Font Loading API is absent
    // The worklog grid auto-focuses a row on load, whose scroll-into-view can push
    // a body row UNDER the position:sticky <th> even after an initial scroll reset —
    // axe then composites the header colour with the row peeking beneath and reports
    // a phantom colour-contrast failure. Blur that focus, let any pending
    // scroll-into-view run, THEN reset every scroll container to the top as the LAST
    // action before the scan, so no row sits under the sticky header when axe samples.
    if (document.activeElement instanceof HTMLElement) {
      document.activeElement.blur();
    }
    await new Promise<void>((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve())));
    window.scrollTo(0, 0);
    document.querySelectorAll('.table-scroll, .modal-page-body').forEach((el) => { el.scrollTop = 0; });
    await new Promise<void>((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve())));
  });
  let builder = new AxeBuilder({ page })
    .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'])
    .exclude('.sf-toolbar');  // Symfony web debug toolbar — not shipped code
  if (scopeSelector) builder = builder.include(scopeSelector);
  const { violations } = await builder.analyze();
  const serious = violations.filter((v) => v.impact === 'serious' || v.impact === 'critical');
  const summary = serious.map((v) => ({ id: v.id, impact: v.impact, nodes: v.nodes.length }));
  expect(serious, JSON.stringify(summary, null, 2)).toEqual([]);
}

for (const colorScheme of ['light', 'dark'] as const) {
  test.describe(`Accessibility (axe-core, WCAG 2.2 AA, serious/critical, ${colorScheme})`, () => {
    // No saved theme preference, so theme-init follows the emulated scheme.
    test.beforeEach(async ({ page }) => {
      await page.emulateMedia({ colorScheme });
    });

    test('/login has no serious/critical a11y violations', async ({ page }) => {
      await page.goto('/login');
      await page.waitForSelector('#form-submit');
      await expectNoSeriousA11y(page);
    });

    test('/ui/tracking has no serious/critical a11y violations', async ({ page }) => {
      await loginIsolated(page);
      await goToWorklogPage(page);
      await expectNoSeriousA11y(page, 'main');
    });

    test('the worklog delete dialog has no serious/critical a11y violations', async ({ page }) => {
      await loginIsolated(page);
      await goToWorklogPage(page);
      try {
        // Inside the cleanup scope: createWorklogEntry can fail after the save
        // (refetch or render wait), and the saved row must still be removed.
        const stamp = await createWorklogEntry(page);
        await clickRowAction(rowByStamp(page, stamp), /^(Delete|Löschen)$/i);
        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();
        // The red confirm button is the state this scan exists for.
        await expect(dialog.locator('.primary-button.is-danger')).toBeVisible();
        await expectNoSeriousA11y(page, '[role="dialog"]');
        await dialog.getByRole('button', { name: /^(Cancel|Abbrechen)$/i }).click();
        await expect(dialog).toBeHidden();
      } finally {
        await cleanupWorklogEntries(page);
      }
    });

    test('/ui/auswertung has no serious/critical a11y violations', async ({ page }) => {
      await loginIsolated(page);
      await goToAuswertungPage(page);
      await expectNoSeriousA11y(page, 'main');
    });

    test('a revoked API token keeps readable contrast', async ({ page }) => {
      await loginIsolated(page);
      await page.goto('/ui/settings/tokens');
      const name = `a11y-revoked-${colorScheme}-${Date.now()}`;
      await page.getByLabel(/^(Token name|Token-Name)$/).fill(name);
      // Full access, so the scope grid needs no picks.
      await page.locator('input[name="apitoken-mode"]').last().check();
      await page.getByRole('button', { name: /^(Create token|Token erstellen)$/ }).click();
      const item = page.locator('.apitoken-item', { hasText: name });
      await item.getByRole('button', { name: /^(Revoke|Widerrufen)$/ }).click();
      await expect(item).toHaveClass(/is-inactive/);
      await expectNoSeriousA11y(page, '.apitoken-list');
    });

    test('future months in the month chips keep readable contrast', async ({ page }) => {
      // Early in the year, so most month chips are in the future.
      await page.clock.setFixedTime(new Date('2026-01-15T12:00:00'));
      await loginIsolated(page);
      await page.goto('/ui/month');
      await page.waitForSelector('.month-chip.is-future');
      await expectNoSeriousA11y(page, '.month-chips');
    });

    test('input placeholders reach 4.5:1 against their field', async ({ page }) => {
      await loginIsolated(page);
      await page.goto('/ui/settings/tokens');
      const field = page.getByLabel(/^(Token name|Token-Name)$/);
      await expect(field).toHaveAttribute('placeholder', /.+/);
      // axe does not check ::placeholder; compute the ratio the way 1.4.3 does,
      // compositing a translucent placeholder colour over the field background.
      const ratio = await field.evaluate((input) => {
        const rgba = (c: string): number[] => {
          const probe = document.createElement('canvas').getContext('2d')!;
          probe.fillStyle = c;
          probe.fillRect(0, 0, 1, 1);
          return Array.from(probe.getImageData(0, 0, 1, 1).data);
        };
        let host: Element | null = input;
        let bg = rgba(getComputedStyle(input).backgroundColor);
        while (bg[3] === 0 && host?.parentElement) {
          host = host.parentElement;
          bg = rgba(getComputedStyle(host).backgroundColor);
        }
        const fg = rgba(getComputedStyle(input, '::placeholder').color);
        const a = fg[3] / 255;
        const mixed = [0, 1, 2].map((i) => fg[i] * a + bg[i] * (1 - a));
        const lum = (c: number[]): number => {
          const [r, g, b] = c.map((v) => {
            const s = v / 255;
            return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
          });
          return 0.2126 * r + 0.7152 * g + 0.0722 * b;
        };
        const [hi, lo] = [lum(mixed), lum(bg)].sort((x, y) => y - x);
        return (hi + 0.05) / (lo + 0.05);
      });
      expect(ratio).toBeGreaterThanOrEqual(4.5);
    });

    test('/ui/admin has no serious/critical a11y violations', async ({ page }) => {
      // The admin page is ROLE_ADMIN-only; the per-worker 'developer' isolation slot
      // can't reach it, so log in explicitly as the admin user. loginAs pulls the
      // password from TEST_USERS (env-var-backed, no credential literal in the spec).
      await loginAs(page, 'myself');
      await goToAdminPage(page);
      await expectNoSeriousA11y(page, 'section.admin-page');
    });
  });
}

/**
 * WCAG 1.4.10 Reflow: at 320 CSS px (1280px at 400% zoom) a page must not scroll
 * sideways. Tables and the settings tab strip scroll inside their own box, which
 * 1.4.10 allows; the document itself has to fit.
 */
test.describe('Reflow at 320 CSS px', () => {
  test.use({ viewport: { width: 320, height: 800 } });

  for (const path of ['/ui/tracking', '/ui/settings/tokens', '/ui/admin/status']) {
    test(`${path} does not scroll sideways`, async ({ page }) => {
      await loginAs(page, 'myself');
      await page.goto(path);
      await page.waitForSelector('main h1');
      await page.evaluate(async () => { await document.fonts?.ready; });
      const { scrollWidth, clientWidth } = await page.evaluate(() => ({
        scrollWidth: document.documentElement.scrollWidth,
        clientWidth: document.documentElement.clientWidth,
      }));
      expect(scrollWidth).toBeLessThanOrEqual(clientWidth);
    });
  }

  // Fitting the page is not enough when a value column shrinks to a few pixels:
  // "localhost" then stands one letter per line. Each value keeps room for a word.
  test('/ui/admin/status keeps its values readable', async ({ page }) => {
    await loginAs(page, 'myself');
    await page.goto('/ui/admin/status');
    await page.waitForSelector('.subsystem-config dd');
    const widths = await page.locator('.status-list dd, .subsystem-config dd').evaluateAll((dds) =>
      dds.map((dd) => dd.getBoundingClientRect().width));
    expect(widths.length).toBeGreaterThan(0);
    expect(Math.min(...widths)).toBeGreaterThanOrEqual(64);
  });
});
