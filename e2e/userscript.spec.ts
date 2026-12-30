/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { test, expect, type Locator, type Page } from '@playwright/test';
import { login } from './helpers/auth';

/**
 * The userscript for Jira Cloud (public/scripts/timeSummaryForJira.js), as
 * TimeTracker serves it, on a stand-in for the Jira page.
 *
 * A script manager sends the request of the script outside the page. Here
 * `page.request` does that: it carries the TimeTracker cookies of the context
 * and is not bound to the origin of the page.
 */

const JIRA = 'https://example.atlassian.net';

interface Answer {
  status: number;
  responseText: string;
}

interface RequestDetails {
  url: string;
  onload: (answer: Answer) => void;
}

declare global {
  interface Window {
    sendAsScriptManager: (url: string) => Promise<Answer>;
    GM_xmlhttpRequest: (details: RequestDetails) => void;
    answers: number;
  }
}

/** Opens a Jira address and runs the script there. Returns the addresses that the script requests. */
async function openJira(page: Page, path: string, answer?: (url: string) => Promise<Answer> | Answer): Promise<string[]> {
  const requested: string[] = [];
  await page.exposeFunction('sendAsScriptManager', async (url: string): Promise<Answer> => {
    requested.push(url);
    if (answer) {
      return answer(url);
    }
    // The script carries the configured address (WEBAUTHN_ALLOWED_ORIGINS), which
    // is not the address of the e2e stack: only the path goes to the stack.
    const response = await page.request.get(new URL(url).pathname, { headers: { Accept: 'application/json' } });

    return { status: response.status(), responseText: await response.text() };
  });
  await page.route(`${JIRA}/**`, (route) =>
    route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>Jira</title><h1>Jira</h1>' })
  );

  const script = await page.request.get('/scripts/timeSummaryForJira.user.js');
  expect(script.ok()).toBe(true);

  await page.goto(JIRA + path);
  await page.evaluate(() => {
    window.answers = 0;
    window.GM_xmlhttpRequest = (details) => {
      void window.sendAsScriptManager(details.url).then((answer) => {
        details.onload(answer);
        window.answers += 1;
      });
    };
  });
  await page.addScriptTag({ content: await script.text() });

  return requested;
}

/** Changes the address as Jira does it: without loading the page. */
async function changeAddress(page: Page, path: string): Promise<void> {
  await page.evaluate((to) => window.history.pushState({}, '', to), path);
}

function times(user: string): Answer {
  return {
    status: 200,
    responseText: JSON.stringify({
      total_time: { time: '1h 30m', seconds: 5400 },
      activities: { Entwicklung: { time: '1h 30m', seconds: 5400 } },
      users: { [user]: { time: '1h 30m', seconds: 5400 } },
    }),
  };
}

const loadButton = (page: Page): Locator => page.getByRole('button', { name: 'Zeiten aus TimeTracker laden' });
const output = (page: Page): Locator => page.getByRole('region', { name: 'TimeTracker' }).getByRole('status');

test.describe('Userscript for Jira Cloud', () => {
  test.use({ locale: 'de-DE' });

  test('shows the times of the ticket in the address', async ({ page }) => {
    await login(page);
    // LK-12 carries two entries in sql/testdata.sql, 30 and 10 minutes.
    const requested = await openJira(page, '/browse/LK-12?focusedCommentId=5');
    await loadButton(page).click();

    await expect(output(page)).toContainText('LK-12');
    await expect(output(page)).toContainText('Gesamtzeit: 40m');
    await expect(output(page)).toContainText('Tätigkeiten');
    await expect(output(page)).toContainText('Personen');
    expect(requested).toHaveLength(1);
    expect(requested[0]).toMatch(/\/getTicketTimeSummary\/LK-12$/);
  });

  test('says that no times are booked', async ({ page }) => {
    await login(page);
    await openJira(page, '/browse/NOSUCHTICKET-9999');
    await loadButton(page).click();

    await expect(output(page)).toContainText('Auf dieses Ticket sind keine Zeiten gebucht.');
  });

  test('links to TimeTracker when nobody is logged in', async ({ page }) => {
    const requested = await openJira(page, '/browse/LK-12');
    await loadButton(page).click();

    const link = output(page).getByRole('link', { name: 'Bitte in TimeTracker anmelden und erneut versuchen.' });
    await expect(link).toBeVisible();
    expect(requested[0]).toBe(`${await link.getAttribute('href')}getTicketTimeSummary/LK-12`);
  });

  test('says that TimeTracker did not answer', async ({ page }) => {
    await openJira(page, '/browse/LK-12', () => ({ status: 500, responseText: 'Internal Server Error' }));
    await loadButton(page).click();

    await expect(output(page)).toContainText('TimeTracker hat nicht geantwortet. Bitte später erneut versuchen.');
  });

  test('shows HTML in a name as text', async ({ page }) => {
    const name = '<img src=x alt=injected>';
    await openJira(page, '/browse/LK-12', () => times(name));
    await loadButton(page).click();

    await expect(output(page)).toContainText(`${name}: 1h 30m`);
    await expect(output(page).locator('img')).toHaveCount(0);
  });

  test('sends no request for a click that the page simulates', async ({ page }) => {
    const requested = await openJira(page, '/browse/LK-12', () => times('a.beispiel'));
    await loadButton(page).evaluate((button: HTMLButtonElement) => button.click());
    expect(requested).toEqual([]);

    await loadButton(page).click();
    await expect(output(page)).toContainText('Gesamtzeit: 1h 30m');
    expect(requested).toHaveLength(1);
  });

  test('removes the times when the address changes to another ticket', async ({ page }) => {
    await openJira(page, '/browse/TIM-1', () => times('a.beispiel'));
    await loadButton(page).click();
    await expect(output(page)).toContainText('TIM-1');

    await changeAddress(page, '/browse/TIM-2');
    await expect(output(page)).toBeEmpty();

    await loadButton(page).click();
    await expect(output(page)).toContainText('TIM-2');
  });

  test('drops an answer that arrives after the change to another ticket', async ({ page }) => {
    let release: (answer: Answer) => void = () => {};
    const held = new Promise<Answer>((resolve) => {
      release = resolve;
    });
    const requested = await openJira(page, '/browse/TIM-2', () => held);
    await loadButton(page).click();
    await expect.poll(() => requested.length).toBe(1);

    await changeAddress(page, '/browse/TIM-3');
    release(times('a.beispiel'));
    await page.waitForFunction(() => window.answers === 1);

    // Read once: a later look at the address would empty the output as well.
    expect(await output(page).textContent()).toBe('');
  });

  test('is visible only on a ticket', async ({ page }) => {
    await openJira(page, '/jira/software/projects/TIM/boards/1');
    await expect(loadButton(page)).toBeHidden();

    await changeAddress(page, '/browse/TIM-1');
    await expect(loadButton(page)).toBeVisible();

    await changeAddress(page, '/jira/software/projects/TIM/boards/1');
    await expect(loadButton(page)).toBeHidden();
  });
});

test.describe('Userscript for Jira Cloud in an English browser', () => {
  test.use({ locale: 'en-GB' });

  test('speaks English', async ({ page }) => {
    await openJira(page, '/browse/TIM-1', () => times('a.example'));
    await page.getByRole('button', { name: 'Load times from TimeTracker' }).click();

    await expect(output(page)).toContainText('Total: 1h 30m');
    await expect(output(page)).toContainText('Activities');
    await expect(output(page)).toContainText('People');
  });
});
