// ==UserScript==
// @name     Timetracker times in JIRA Cloud
// @version  3
// @description Display tracked times on the JIRA Cloud ticket details page
// @match    https://*.atlassian.net/*
// @connect  timetracker
// @grant    GM.xmlHttpRequest
// @grant    GM_xmlhttpRequest
// @noframes
// ==/UserScript==

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

// TimeTracker serves this file under /scripts/timeSummaryForJira.user.js and puts
// its own address into the @connect line and into baseUrl. Script managers
// recognise an installed script by its @name: under another name, a new version
// runs beside the installed one instead of replacing it.

(function () {
    'use strict';

    const baseUrl = 'https://timetracker/';

    const texts = {
        en: {
            load: 'Load times from TimeTracker',
            none: 'No times are booked on this ticket.',
            login: 'Log in to TimeTracker, then try again.',
            error: 'TimeTracker did not answer. Try again later.',
            total: 'Total',
            activities: 'Activities',
            people: 'People',
        },
        de: {
            load: 'Zeiten aus TimeTracker laden',
            none: 'Auf dieses Ticket sind keine Zeiten gebucht.',
            login: 'Bitte in TimeTracker anmelden und erneut versuchen.',
            error: 'TimeTracker hat nicht geantwortet. Bitte später erneut versuchen.',
            total: 'Gesamtzeit',
            activities: 'Tätigkeiten',
            people: 'Personen',
        },
    };
    const language = navigator.language.startsWith('de') ? 'de' : 'en';
    const t = texts[language];

    const panel = document.createElement('section');
    panel.lang = language;
    panel.setAttribute('aria-label', 'TimeTracker');
    panel.style.cssText = 'position:fixed;right:16px;bottom:16px;z-index:400;max-width:320px;max-height:50vh;'
        + 'color-scheme:light;overflow:auto;padding:12px;border-radius:4px;background:#fff;color:#172b4d;'
        + 'box-shadow:0 2px 8px rgba(9,30,66,.35);font:14px/1.5 sans-serif';

    const button = element('button', t.load);
    button.type = 'button';
    button.style.cssText = 'padding:6px 12px;border:0;border-radius:4px;background:#0052cc;color:#fff;font:inherit;cursor:pointer';

    const output = document.createElement('div');
    output.setAttribute('role', 'status');
    panel.append(button, output);

    // Jira changes from one ticket to the next without loading the page, so the
    // panel follows the address: it shows nothing about a ticket that is gone.
    let shownTicket;
    let lastRequest = 0;
    followAddress();
    setInterval(followAddress, 1000);
    document.body.append(panel);

    button.addEventListener('click', (event) => {
        followAddress();
        const ticket = shownTicket;
        // Only a click of the person loads data, not a click that the page simulates.
        if (!event.isTrusted || ticket === null) {
            return;
        }

        const number = ++lastRequest;
        const show = (...nodes) => {
            followAddress();
            // The answer can arrive after the change to another ticket or after a newer one.
            if (number === lastRequest && ticketKey() === ticket) {
                output.replaceChildren(heading(ticket), ...nodes);
            }
        };
        const showError = () => show(element('div', t.error));

        request({
            method: 'GET',
            url: baseUrl + 'getTicketTimeSummary/' + encodeURIComponent(ticket),
            headers: { Accept: 'application/json' },
            withCredentials: true, // Greasemonkey sends the cookies only with this option.
            timeout: 15000,
            onload: (response) => show(...result(response)),
            onerror: showError,
            ontimeout: showError,
        });
    });

    /** The script manager sends the request, so the page needs no access to TimeTracker. */
    function request(details) {
        if (typeof GM_xmlhttpRequest === 'function') {
            GM_xmlhttpRequest(details);
        } else {
            GM.xmlHttpRequest(details);
        }
    }

    function ticketKey() {
        return /^\/browse\/([A-Z][A-Z0-9_]*-\d+)/.exec(location.pathname)?.[1] ?? null;
    }

    function followAddress() {
        const ticket = ticketKey();
        if (ticket !== shownTicket) {
            shownTicket = ticket;
            output.replaceChildren();
            panel.style.display = ticket === null ? 'none' : '';
        }
    }

    function result(response) {
        if (response.status === 404) {
            return [element('div', t.none)];
        }

        const data = parse(response.responseText);
        if (response.status === 200 && data?.total_time) {
            return [
                heading(t.total + ': ' + data.total_time.time),
                ...group(t.activities, data.activities),
                ...group(t.people, data.users),
            ];
        }

        // Without a session, the answer is the login page or a refusal.
        if ([200, 401, 403].includes(response.status)) {
            return [loginLink()];
        }

        return [element('div', t.error)];
    }

    function parse(text) {
        try {
            return JSON.parse(text);
        } catch {
            return null;
        }
    }

    function group(title, times) {
        return [
            heading(title),
            ...Object.entries(times ?? {}).map(([name, value]) => element('div', name + ': ' + value.time)),
        ];
    }

    function loginLink() {
        const link = element('a', t.login);
        link.href = baseUrl;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.style.cssText = 'color:#0052cc;text-decoration:underline';

        return link;
    }

    function heading(text) {
        const node = element('div', text);
        node.style.cssText = 'margin-top:8px;font-weight:bold';

        return node;
    }

    function element(tag, text) {
        const node = document.createElement(tag);
        node.textContent = text;

        return node;
    }
})();
