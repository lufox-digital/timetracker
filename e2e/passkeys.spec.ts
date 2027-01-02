/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { test, expect } from '@playwright/test';

import { login, logout } from './helpers/auth';
import { goToWorklogPage } from './helpers/navigation';
import {
  isSignedIn,
  openSecuritySettings,
  passkeyButton,
  passkeyRows,
  passkeySignIn,
  recordPasskeyMediations,
  registerPasskey,
  removeAllPasskeys,
  VirtualAuthenticator,
  withoutPasskeyAutofill,
} from './helpers/passkeys';

/**
 * Passkeys in a real Chromium with a virtual authenticator (ADR-018 D3). The
 * Playwright project `passkeys` opens the app as http://localhost, which is a
 * secure context and the allowed origin of the default configuration; its host
 * is the RP ID.
 *
 * The tests share one account and its list of passkeys, so they run one after
 * the other.
 */
test.describe.configure({ mode: 'default' });

test.describe('Passkeys', () => {
  let device: VirtualAuthenticator;

  test.beforeEach(async ({ page }) => {
    device = await VirtualAuthenticator.attach(page);
  });

  // In a context of its own: a test can end signed out, or with the autofill on.
  test.afterEach(async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    await login(page);
    await removeAllPasskeys(page);
    await context.close();
  });

  test('a registered passkey signs in with the button', async ({ page }) => {
    await withoutPasskeyAutofill(page);
    await login(page);
    await openSecuritySettings(page);
    // A run that was killed before its cleanup can have left passkeys behind.
    const before = await passkeyRows(page).count();
    await registerPasskey(page);
    expect(await device.passkeyCount()).toBe(1);
    await logout(page);

    const answer = passkeySignIn(page);
    await passkeyButton(page).click();

    expect((await answer).status()).toBe(200);
    await page.waitForURL(/\/ui\//);
    await openSecuritySettings(page);
    await expect(passkeyRows(page)).toHaveCount(before + 1);
  });

  test('a registered passkey signs in through the autofill', async ({ page }) => {
    await login(page);
    await openSecuritySettings(page);
    await registerPasskey(page);
    const mediations = await recordPasskeyMediations(page);

    // No click on the login page: the request it starts on load takes the passkey.
    const answer = passkeySignIn(page);
    await page.locator('.badge-logout').click();

    expect((await answer).status()).toBe(200);
    await page.waitForURL(/\/ui\//);
    expect(mediations).toEqual(['conditional']);
  });

  test('a removed passkey no longer signs in', async ({ page }) => {
    await withoutPasskeyAutofill(page);
    await login(page);
    await openSecuritySettings(page);
    await registerPasskey(page);
    await removeAllPasskeys(page);
    await logout(page);

    // The device still offers the passkey; the server refuses it.
    expect(await device.passkeyCount()).toBe(1);
    const answer = passkeySignIn(page);
    await passkeyButton(page).click();

    expect((await answer).status()).toBe(401);
    await expect(page.getByRole('alert')).toBeVisible();
    expect(new URL(page.url()).pathname).toBe('/login');
  });

  test('a passkey continues an expired session in place', async ({ page, context }) => {
    await withoutPasskeyAutofill(page);
    await login(page);
    await openSecuritySettings(page);
    await registerPasskey(page);
    await goToWorklogPage(page);
    // Gone after a page load, which would discard unsaved work.
    await page.evaluate(() => {
      Object.assign(window, { sameDocument: true });
    });
    await context.clearCookies();
    await page.getByRole('button', { name: /^(Refresh|Aktualisieren)$/ }).click();
    const overlay = page.locator('.session-card');
    await expect(overlay).toBeVisible();

    const answer = passkeySignIn(page);
    // The overlay closes before the app fetches its data again, and a fetch
    // without a session (401) opens it again.
    const refetch = page.waitForResponse(
      (response) => new URL(response.url()).pathname.startsWith('/getData/') && response.status() === 200
    );
    await passkeyButton(overlay).click();

    expect((await answer).status()).toBe(200);
    await refetch;
    expect(await isSignedIn(page)).toBe(true);
    await expect(overlay).toBeHidden();
    expect(new URL(page.url()).pathname).toBe('/ui/tracking');
    expect(await page.evaluate(() => 'sameDocument' in window)).toBe(true);
  });
});
