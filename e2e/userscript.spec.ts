/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { test, expect, request as playwrightRequest, type Locator, type Page } from '@playwright/test';
import { login } from './helpers/auth';

/**
 * The userscript for Jira Cloud (public/scripts/timeSummaryForJira.js), as
 * TimeTracker serves it, on a stand-in for the Jira page.
 *
 * A script manager sends the request of the script outside the page. Here
 * `page.request` does that: it carries the TimeTracker cookies of the context
 * and is not bound to the origin of the page. Greasemonkey differs from the
 * other managers: it knows only GM.xmlHttpRequest, and it sends the cookies only
 * for `withCredentials`.
 */

const JIRA = 'https://example.atlassian.net';

/** English, with the link style of a dark theme. */
const JIRA_PAGE = `<!doctype html><html lang="en"><title>Jira</title>
  <style>html { color-scheme: dark } a { color: #669df1; text-decoration: none }</style><h1>Jira</h1></html>`;

interface Answer {
  status: number;
  responseText: string;
}

/** What the script manager reports instead of an answer. */
type Failure = 'error' | 'timeout';

interface RequestDetails {
  url: string;
  withCredentials?: boolean;
  onload: (answer: Answer) => void;
  onerror: () => void;
  ontimeout: () => void;
}

interface JiraOptions {
  answer?: (url: string) => Promise<Answer> | Answer | Failure;
  manager?: 'greasemonkey' | 'other';
}

declare global {
  interface Window {
    sendAsScriptManager: (url: string, withCookies: boolean) => Promise<Answer | Failure>;
    GM_xmlhttpRequest?: (details: RequestDetails) => void;
    GM?: { xmlHttpRequest: (details: RequestDetails) => void };
    /** What the panel shows right after each answer, before the script looks at the address again. */
    shown: (string | null | undefined)[];
  }
}

/** Opens a Jira address and runs the script there. Returns the addresses that the script requests. */
async function openJira(page: Page, path: string, { answer, manager = 'other' }: JiraOptions = {}): Promise<string[]> {
  const requested: string[] = [];
  await page.exposeFunction('sendAsScriptManager', async (url: string, withCookies: boolean): Promise<Answer | Failure> => {
    requested.push(url);
    if (answer) {
      return answer(url);
    }
    // The script carries the configured address (WEBAUTHN_ALLOWED_ORIGINS), which
    // is not the address of the e2e stack: only the path goes to the stack.
    const sender = withCookies ? page.request : await playwrightRequest.newContext({ baseURL: test.info().project.use.baseURL });
    const response = await sender.get(new URL(url).pathname, { headers: { Accept: 'application/json' } });

    return { status: response.status(), responseText: await response.text() };
  });
  await page.route(`${JIRA}/**`, (route) =>
    route.fulfill({ contentType: 'text/html', body: JIRA_PAGE })
  );

  // The stack lists http://localhost, which serves only requests to that address.
  const script = await page.request.get('/scripts/timeSummaryForJira.user.js', { headers: { Host: 'localhost' } });
  expect(script.ok()).toBe(true);

  await page.goto(JIRA + path);
  await page.evaluate((isGreasemonkey) => {
    window.shown = [];
    const send = (details: RequestDetails): void => {
      const withCookies = !isGreasemonkey || details.withCredentials === true;
      void window.sendAsScriptManager(details.url, withCookies).then((result) => {
        if (result === 'error') {
          details.onerror();
        } else if (result === 'timeout') {
          details.ontimeout();
        } else {
          details.onload(result);
        }
        window.shown.push(document.querySelector('[role=status]')?.textContent);
      });
    };
    if (isGreasemonkey) {
      window.GM = { xmlHttpRequest: send };
    } else {
      window.GM_xmlhttpRequest = send;
    }
  }, manager === 'greasemonkey');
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
    // The page is English, the panel German.
    await expect(page.getByRole('region', { name: 'TimeTracker' })).toHaveAttribute('lang', 'de');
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
    // The panel is white, so the link must not take its style from the Jira page.
    await expect(link).toHaveCSS('color', 'rgb(0, 82, 204)');
    await expect(link).toHaveCSS('text-decoration-line', 'underline');
    expect(requested[0]).toBe(`${await link.getAttribute('href')}getTicketTimeSummary/LK-12`);
  });

  test('says that TimeTracker did not answer', async ({ page }) => {
    await openJira(page, '/browse/LK-12', { answer: () => ({ status: 500, responseText: 'Internal Server Error' }) });
    await loadButton(page).click();

    await expect(output(page)).toContainText('TimeTracker hat nicht geantwortet. Bitte später erneut versuchen.');
  });

  for (const failure of ['error', 'timeout'] as const) {
    test(`says that TimeTracker did not answer after the ${failure} of a request`, async ({ page }) => {
      await openJira(page, '/browse/LK-12', { answer: () => failure });
      await loadButton(page).click();

      await expect(output(page)).toContainText('TimeTracker hat nicht geantwortet. Bitte später erneut versuchen.');
    });
  }

  test('sends the session with Greasemonkey', async ({ page }) => {
    await login(page);
    await openJira(page, '/browse/LK-12', { manager: 'greasemonkey' });
    await loadButton(page).click();

    await expect(output(page)).toContainText('Gesamtzeit: 40m');
  });

  test('shows HTML in a name as text', async ({ page }) => {
    const name = '<img src=x alt=injected>';
    await openJira(page, '/browse/LK-12', { answer: () => times(name) });
    await loadButton(page).click();

    await expect(output(page)).toContainText(`${name}: 1h 30m`);
    await expect(output(page).locator('img')).toHaveCount(0);
  });

  test('sends no request for a click that the page simulates', async ({ page }) => {
    const requested = await openJira(page, '/browse/LK-12', { answer: () => times('a.beispiel') });
    await loadButton(page).evaluate((button: HTMLButtonElement) => button.click());
    expect(requested).toEqual([]);

    await loadButton(page).click();
    await expect(output(page)).toContainText('Gesamtzeit: 1h 30m');
    expect(requested).toHaveLength(1);
  });

  test('removes the times when the address changes to another ticket', async ({ page }) => {
    await openJira(page, '/browse/TIM-1', { answer: () => times('a.beispiel') });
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
    const requested = await openJira(page, '/browse/TIM-2', { answer: () => held });
    await loadButton(page).click();
    await expect.poll(() => requested.length).toBe(1);

    await changeAddress(page, '/browse/TIM-3');
    release(times('a.beispiel'));

    await expect.poll(() => page.evaluate(() => window.shown)).toEqual(['']);
  });

  test('keeps the result when the person came back to the ticket before the answer', async ({ page }) => {
    await page.clock.install();
    let release: (answer: Answer) => void = () => {};
    const held = new Promise<Answer>((resolve) => {
      release = resolve;
    });
    const requested = await openJira(page, '/browse/TIM-1', { answer: () => held });
    await loadButton(page).click();
    await expect.poll(() => requested.length).toBe(1);

    // The script looks at the address once a second.
    await changeAddress(page, '/browse/TIM-2');
    await page.clock.runFor(1000);
    await changeAddress(page, '/browse/TIM-1');
    release(times('a.beispiel'));
    await expect.poll(() => page.evaluate(() => window.shown.length)).toBe(1);

    await page.clock.runFor(1000);
    expect(await output(page).textContent()).toContain('Gesamtzeit: 1h 30m');
  });

  test('keeps the newer result when an older request ends later', async ({ page }) => {
    let release: (answer: Answer) => void = () => {};
    const held = new Promise<Answer>((resolve) => {
      release = resolve;
    });
    let count = 0;
    const requested = await openJira(page, '/browse/TIM-1', { answer: () => (++count === 1 ? held : times('b.newer')) });
    await loadButton(page).click();
    await expect.poll(() => requested.length).toBe(1);
    await loadButton(page).click();
    await expect(output(page)).toContainText('b.newer');

    release({ status: 500, responseText: 'Internal Server Error' });
    await expect.poll(() => page.evaluate(() => window.shown.length)).toBe(2);
    await expect(output(page)).toContainText('b.newer');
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
    await openJira(page, '/browse/TIM-1', { answer: () => times('a.example') });
    await page.getByRole('button', { name: 'Load times from TimeTracker' }).click();

    await expect(output(page)).toContainText('Total: 1h 30m');
    await expect(output(page)).toContainText('Activities');
    await expect(output(page)).toContainText('People');
    await expect(page.getByRole('region', { name: 'TimeTracker' })).toHaveAttribute('lang', 'en');
  });
});
