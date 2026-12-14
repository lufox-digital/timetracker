/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import AxeBuilder from '@axe-core/playwright';
import { test, expect } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';
import { loginAs, loginIsolated } from './helpers/auth';
import { goToWorklogPage, goToAuswertungPage, goToAdminPage, hideDebugToolbar } from './helpers/navigation';
import { installFrozenClock } from './helpers/clock';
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
 * sleeps. Three tests write: the delete-dialog scan creates one entry and removes
 * it; the revoked-token test and the long-token-name reflow test each create a
 * token and leave it revoked, as the API has no endpoint that deletes a token
 * (create, list and revoke only).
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

/**
 * The WCAG 1.4.3 contrast ratio of an element's text (or of a pseudo-element such
 * as ::placeholder, which axe does not check) against the background as painted:
 * translucent layers are blended over the first opaque one below them, or over
 * the canvas, and a translucent text colour over the result.
 */
async function textContrast(locator: Locator, pseudo?: string): Promise<number> {
  return locator.evaluate((el, pseudo) => {
    const rgba = (c: string): number[] => {
      const probe = document.createElement('canvas').getContext('2d')!;
      probe.fillStyle = c;
      probe.fillRect(0, 0, 1, 1);
      return Array.from(probe.getImageData(0, 0, 1, 1).data);
    };
    // The background as painted: collect the layers up to the first
    // opaque one (or the canvas) and blend the translucent ones over it.
    const layers: number[][] = [];
    for (let host: Element | null = el; host; host = host.parentElement) {
      const layer = rgba(getComputedStyle(host).backgroundColor);
      layers.push(layer);
      if (layer[3] === 255) break;
    }
    if (layers.at(-1)![3] !== 255) {
      const canvas = document.createElement('div');
      canvas.style.background = 'Canvas';
      document.body.append(canvas);
      layers.push(rgba(getComputedStyle(canvas).backgroundColor));
      canvas.remove();
    }
    let bg = layers.pop()!;
    for (const layer of layers.reverse()) {
      const la = layer[3] / 255;
      bg = [0, 1, 2].map((i) => layer[i] * la + bg[i] * (1 - la)).concat(255);
    }
    const fg = rgba(getComputedStyle(el, pseudo).color);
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
  }, pseudo);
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
      // The date the server is frozen at (2024-01-15), early in the year, so most
      // month chips are in the future.
      await installFrozenClock(page);
      await loginIsolated(page);
      await page.goto('/ui/month');
      await page.waitForSelector('.month-chip.is-future');
      await expectNoSeriousA11y(page, '.month-chips');
    });

    test('month chips keep a readable label on hover; a future one gives no hover cue', async ({ page }) => {
      await installFrozenClock(page);
      await loginIsolated(page);
      // Frozen today is 2024-01-15: in 2023 every month is past, June is selected.
      await page.goto('/ui/month?year=2023&month=6');
      const active = page.locator('.month-chip.is-active');
      await expect(active).toHaveCount(1);
      for (const chip of [active, page.locator('a.month-chip:not(.is-active)').first()]) {
        await chip.hover();
        expect(await textContrast(chip)).toBeGreaterThanOrEqual(4.5);
      }
      await page.goto('/ui/month');
      const future = page.locator('.month-chip.is-future').first();
      const look = () => future.evaluate((el) => {
        const style = getComputedStyle(el);
        return [style.color, style.borderColor].join(' ');
      });
      await page.mouse.move(0, 0);
      const resting = await look();
      await future.hover();
      expect(await look()).toBe(resting);
    });

    test('input placeholders reach 4.5:1 against their field', async ({ page }) => {
      await loginIsolated(page);
      await page.goto('/ui/settings/tokens');
      const field = page.getByLabel(/^(Token name|Token-Name)$/);
      await expect(field).toHaveAttribute('placeholder', /.+/);
      expect(await textContrast(field, '::placeholder')).toBeGreaterThanOrEqual(4.5);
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

  // Each page's own content, not only its heading: the status page renders its
  // lists once its request has answered, and an empty page always fits. The token
  // list shows its "no tokens" hint while it loads, so that page also waits until
  // the network is idle.
  const ready: Record<string, string[]> = {
    '/ui/tracking': ['table.tracking-table tbody tr'],
    '/ui/settings/tokens': ['.apitoken-mode-options'],
    '/ui/admin/status': ['.status-list dd', '.subsystem-config dd'],
  };
  for (const [path, selectors] of Object.entries(ready)) {
    test(`${path} does not scroll sideways`, async ({ page }) => {
      await loginAs(page, 'myself');
      await page.goto(path);
      for (const selector of selectors) {
        await page.waitForSelector(selector);
      }
      await page.waitForLoadState('networkidle');
      await page.evaluate(async () => { await document.fonts?.ready; });
      const { scrollWidth, clientWidth } = await page.evaluate(() => ({
        scrollWidth: document.documentElement.scrollWidth,
        clientWidth: document.documentElement.clientWidth,
      }));
      expect(scrollWidth).toBeLessThanOrEqual(clientWidth);
    });
  }

  for (const density of ['comfort', 'ultra-compact']) {
    test(`the header keeps its menu button on screen in the ${density} density`, async ({ page }) => {
      await loginAs(page, 'myself');
      await page.goto('/ui/tracking');
      await page.waitForSelector('table.tracking-table tbody tr');
      // The density setting is stored per user; set the attribute it applies, so
      // the test does not change the shared account.
      await page.evaluate((value) => { document.documentElement.dataset.density = value; }, density);
      const { right, clientWidth } = await page.evaluate(() => {
        const controls = Array.from(document.querySelectorAll<HTMLElement>('.app-header button, .app-header a'))
          .filter((el) => el.getBoundingClientRect().width > 0);
        return {
          right: Math.max(...controls.map((el) => el.getBoundingClientRect().right)),
          clientWidth: document.documentElement.clientWidth,
        };
      });
      expect(right).toBeLessThanOrEqual(clientWidth);
    });
  }

  // A user may name a token with one long word; with its badge it must still fit.
  test('/ui/settings/tokens fits a long token name without spaces', async ({ page }) => {
    await loginIsolated(page);
    await page.goto('/ui/settings/tokens');
    const name = `reflow${Date.now()}${'x'.repeat(60)}`;
    await page.getByLabel(/^(Token name|Token-Name)$/).fill(name);
    await page.locator('input[name="apitoken-mode"]').last().check();
    await page.getByRole('button', { name: /^(Create token|Token erstellen)$/ }).click();
    const item = page.locator('.apitoken-item', { hasText: name });
    await item.getByRole('button', { name: /^(Revoke|Widerrufen)$/ }).click();
    await expect(item.locator('.apitoken-badge')).toBeVisible();
    const { scrollWidth, clientWidth } = await page.evaluate(() => ({
      scrollWidth: document.documentElement.scrollWidth,
      clientWidth: document.documentElement.clientWidth,
    }));
    expect(scrollWidth).toBeLessThanOrEqual(clientWidth);
  });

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

// The narrow-card cap of the status lists must not reach a wide card: there a
// package name has room and stays on one line.
test.describe('Status page at 1440 CSS px', () => {
  test.use({ viewport: { width: 1440, height: 900 } });

  test('keeps package names on one line', async ({ page }) => {
    await loginAs(page, 'myself');
    await page.goto('/ui/admin/status');
    await page.waitForSelector('.status-list dd');
    await page.evaluate(async () => { await document.fonts?.ready; });
    const lines = await page.locator('.status-list dt', { hasText: '/' }).evaluateAll((dts) =>
      dts.map((dt) => {
        const range = document.createRange();
        range.selectNodeContents(dt);
        return new Set(Array.from(range.getClientRects()).map((rect) => Math.round(rect.top))).size;
      }));
    expect(lines.length).toBeGreaterThan(0);
    expect(Math.max(...lines)).toBe(1);
  });
});
