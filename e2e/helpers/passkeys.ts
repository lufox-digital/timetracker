/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { expect, type CDPSession, type Locator, type Page, type Response } from '@playwright/test';

/**
 * A device with a screen lock: Chromium's virtual authenticator (CDP domain
 * WebAuthn) with discoverable credentials and user verification.
 */
export class VirtualAuthenticator {
  private constructor(
    private readonly cdp: CDPSession,
    private readonly authenticatorId: string
  ) {}

  static async attach(page: Page): Promise<VirtualAuthenticator> {
    const cdp = await page.context().newCDPSession(page);
    await cdp.send('WebAuthn.enable');
    const { authenticatorId } = await cdp.send('WebAuthn.addVirtualAuthenticator', {
      options: {
        protocol: 'ctap2',
        transport: 'internal',
        hasResidentKey: true,
        hasUserVerification: true,
        isUserVerified: true,
        automaticPresenceSimulation: true,
      },
    });

    return new VirtualAuthenticator(cdp, authenticatorId);
  }

  /** The number of passkeys on the device. */
  async passkeyCount(): Promise<number> {
    const { credentials } = await this.cdp.send('WebAuthn.getCredentials', {
      authenticatorId: this.authenticatorId,
    });

    return credentials.length;
  }
}

/**
 * Switches the passkey autofill off for every page of the context. The virtual
 * authenticator answers an autofill request without a click, so a test of the
 * button needs a page that starts none.
 */
export async function withoutPasskeyAutofill(page: Page): Promise<void> {
  await page.addInitScript(() => {
    PublicKeyCredential.isConditionalMediationAvailable = () => Promise.resolve(false);
  });
}

/**
 * Records the `mediation` option of every passkey request the page makes from
 * its next load on. 'conditional' is the autofill; any other value opens a
 * dialog. The virtual authenticator answers both alike.
 */
export async function recordPasskeyMediations(page: Page): Promise<string[]> {
  const mediations: string[] = [];
  await page.exposeFunction('recordPasskeyMediation', (mediation: string) => {
    mediations.push(mediation);
  });
  await page.addInitScript(() => {
    const { recordPasskeyMediation } = window as unknown as {
      recordPasskeyMediation: (mediation: string) => Promise<void>;
    };
    const get = navigator.credentials.get.bind(navigator.credentials);
    navigator.credentials.get = async (options) => {
      await recordPasskeyMediation(String(options?.mediation));

      return get(options);
    };
  });

  return mediations;
}

/** Whether the server knows the page's session, asked with the page's cookies. */
export const isSignedIn = (page: Page): Promise<boolean> =>
  page.evaluate(async () => {
    const { loginStatus } = (await (await fetch('/status/check')).json()) as { loginStatus: boolean };

    return loginStatus;
  });

export const passkeyRows = (page: Page): Locator => page.locator('.security-passkey-list li');

export const passkeyButton = (scope: Page | Locator): Locator =>
  scope.getByRole('button', { name: /^(Mit Passkey anmelden|Sign in with a passkey)$/ });

/** Waits for the answer to the assertion the browser posts at a passkey sign-in. */
export const passkeySignIn = (page: Page): Promise<Response> =>
  page.waitForResponse((response) => new URL(response.url()).pathname === '/login/passkey');

/** Opens Settings → Security and waits until the page shows the list the server sent. */
export async function openSecuritySettings(page: Page): Promise<void> {
  const list = page.waitForResponse((response) => response.url().includes('/settings/security/passkeys/list'));
  await page.goto('/ui/settings/security');
  const response = await list;
  expect(response.status()).toBe(200);
  const { passkeys } = (await response.json()) as { passkeys: unknown[] };
  await expect(passkeyRows(page)).toHaveCount(passkeys.length);
}

export async function registerPasskey(page: Page): Promise<void> {
  const before = await passkeyRows(page).count();
  await page.getByRole('button', { name: /^(Passkey hinzufügen|Add a passkey)$/ }).click();
  await expect(passkeyRows(page)).toHaveCount(before + 1, { timeout: 15000 });
}

/** Removes every passkey of the signed-in user through the settings page. */
export async function removeAllPasskeys(page: Page): Promise<void> {
  await openSecuritySettings(page);
  for (let left = await passkeyRows(page).count(); left > 0; left -= 1) {
    await passkeyRows(page).first().getByRole('button', { name: /^(Entfernen|Remove)$/ }).click();
    await expect(passkeyRows(page)).toHaveCount(left - 1, { timeout: 15000 });
  }
}
