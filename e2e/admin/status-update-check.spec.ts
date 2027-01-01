/*
 * Copyright (c) 2027 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { expect, test } from '@playwright/test';
import { loginAs } from '../helpers/auth';

/**
 * The update check on Administration > Status, with the Content-Security-Policy that the
 * application really sends. A browser may ask the application only (connect-src 'self'),
 * so the application asks GitHub. docker/nginx/e2e.conf gives the test stack a revision and
 * answers in the place of GitHub: three commits behind.
 */
test.describe('Update check on the status page', () => {
  test('tells how far the build is behind, without a request to another host', async ({ page, baseURL }) => {
    const otherHosts: string[] = [];
    const ownHost = new URL(baseURL ?? '').host;
    page.on('request', (request) => {
      const url = new URL(request.url());
      if (url.protocol.startsWith('http') && url.host !== ownHost) {
        otherHosts.push(request.url());
      }
    });

    await loginAs(page, 'myself');
    const response = await page.goto('/ui/admin/status');

    const policy = response?.headers()['content-security-policy'] ?? '';
    expect(policy.split('; ')).toContain("connect-src 'self'");

    const update = page.locator('.status-list dd[aria-live="polite"]');
    await expect(update).toContainText(/Update verfügbar \(3 Commits zurück\)|Update available \(3 commits behind\)/, { timeout: 15000 });
    await expect(update.getByRole('link')).toHaveAttribute(
      'href',
      'https://github.com/lufox-digital/timetracker/compare/0123456789abcdef0123456789abcdef01234567...main',
    );
    expect(otherHosts).toEqual([]);
  });
});
