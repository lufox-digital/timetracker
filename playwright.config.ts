/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { defineConfig, devices } from '@playwright/test';

const appUrl = process.env.E2E_BASE_URL || 'http://localhost:8766';

/**
 * Browsers offer WebAuthn in a secure context only: over https, or on localhost.
 * The passkey project therefore opens http://localhost, which is the allowed
 * origin of the default configuration and whose host is the RP ID. Chromium
 * connects that name to the host and port of the app.
 */
const passkeyOrigin = 'http://localhost';
const { hostname, port } = new URL(appUrl);
const passkeySpec = /passkeys\.spec\.ts$/;

/** The initial localStorage of a context; see `storageState` in the config. */
const seededStorage = (origin: string) => ({
  cookies: [],
  origins: [
    {
      origin,
      localStorage: [
        { name: 'tt-worklog-view', value: 'flat' },
        // The one-time shortcut hint is a fixed overlay that can cover a click
        // target on the first /ui load.
        { name: 'tt-kbd-hint-seen', value: '1' },
      ],
    },
  ],
});

/**
 * Playwright E2E Test Configuration
 *
 * E2E tests run against a dedicated test stack:
 * - `make e2e` starts the E2E stack on port 8766 and runs tests
 * - `make e2e-up` starts only the stack for manual testing
 * - `make e2e-run` runs tests against an already-running stack
 *
 * The E2E stack uses:
 * - APP_ENV=test with .env.test.local overrides
 * - Local LDAP server (ldap-dev container)
 * - Main database with test users
 *
 * @see https://playwright.dev/docs/test-configuration
 */
export default defineConfig({
  testDir: './e2e',
  fullyParallel: true,
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 2 : 0,
  // In CI with sharding, use 2 workers per shard for parallelism
  workers: process.env.CI ? 2 : undefined,
  reporter: [
    ['html', { open: 'never' }],
    ['list'],
  ],
  use: {
    // E2E stack runs on port 8766 by default
    baseURL: appUrl,
    // Every context starts in the worklog's FLAT view. The app defaults to the
    // grouped one, which packs several fields into a single cell and therefore has
    // no td[data-col-key="start"] — the columns nearly every spec addresses. A spec
    // that wants the grouped view sets the key itself (it survives, this only seeds
    // the initial state). Set here rather than in the login helper because several
    // specs log in through their own.
    storageState: seededStorage(appUrl),
    trace: 'on-first-retry',
    screenshot: 'only-on-failure',
    // Record only during a retry (#624 QW9): the happy path captures no video,
    // while a flaky test still yields one from its first retry.
    video: 'on-first-retry',
  },
  projects: [
    {
      name: 'chromium',
      testIgnore: passkeySpec,
      use: { ...devices['Desktop Chrome'] },
    },
    {
      name: 'passkeys',
      testMatch: passkeySpec,
      use: {
        ...devices['Desktop Chrome'],
        baseURL: passkeyOrigin,
        storageState: seededStorage(passkeyOrigin),
        launchOptions: {
          args: [`--host-resolver-rules=MAP localhost:80 ${hostname}:${port || '80'}`],
        },
      },
    },
  ],
  // Web server is managed by Makefile (make e2e-up)
  // Use `make e2e` to run tests with automatic stack management
  webServer: process.env.CI
    ? undefined
    : {
        command: 'make e2e-up',
        url: 'http://localhost:8766/login',
        reuseExistingServer: true,
        timeout: 120000, // 2 minutes for container startup
      },
});
