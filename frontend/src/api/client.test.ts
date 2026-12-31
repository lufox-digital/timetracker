/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { afterEach, describe, expect, it, vi } from 'vitest'

import { sessionExpired, setSessionExpired } from '../lib/session'
import { ApiError, apiErrorMessage, getFile, getJson, JiraAuthorizationRequiredError, postForm, postJson, postSignIn, SessionExpiredError, ValidationError } from './client'

interface FakeResponse {
  ok?: boolean
  status?: number
  redirected?: boolean
  url?: string
  contentType?: string
  disposition?: string
  ticketsWithoutTitle?: string
  body?: string
}

function mockFetch(fake: FakeResponse) {
  const status = fake.status ?? 200
  const response: Record<string, unknown> = {
    ok: fake.ok ?? (status >= 200 && status < 300),
    status,
    redirected: fake.redirected ?? false,
    url: fake.url ?? 'http://localhost/x',
    headers: {
      get: (h: string) => {
        const name = h.toLowerCase()
        if (name === 'content-disposition') {
          return fake.disposition ?? null
        }

        if (name === 'x-tickets-without-title') {
          return fake.ticketsWithoutTitle ?? null
        }

        return name === 'content-type' ? (fake.contentType ?? 'application/json') : null
      },
    },
    json: async () => JSON.parse(fake.body ?? 'null'),
    text: async () => fake.body ?? '',
    blob: async () => new Blob([fake.body ?? '']),
  }
  response.clone = () => response
  const fetchMock = vi.fn().mockResolvedValue(response)
  vi.stubGlobal('fetch', fetchMock)

  return fetchMock
}

describe('api/client', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
    setSessionExpired(false) // reset the app-wide signal between tests
  })

  describe('getJson', () => {
    it('appends params, sends Accept JSON, and returns parsed body', async () => {
      const fetchMock = mockFetch({ body: '{"a":1}' })
      const result = await getJson<{ a: number }>('/x', { a: 1, b: 'q' })

      expect(result).toEqual({ a: 1 })
      const url = String(fetchMock.mock.calls[0]![0])
      expect(url).toContain('/x?')
      expect(url).toContain('a=1')
      expect(url).toContain('b=q')
      expect(fetchMock.mock.calls[0]![1]).toMatchObject({ credentials: 'same-origin', headers: { Accept: 'application/json' } })
    })

    it('throws ApiError on a non-ok response', async () => {
      mockFetch({ ok: false, status: 500 })
      await expect(getJson('/x')).rejects.toMatchObject({ name: 'ApiError', status: 500 })
    })

    it('raises session-expired (no navigation) when an ok response is not JSON', async () => {
      mockFetch({ status: 200, contentType: 'text/html' })
      await expect(getJson('/x')).rejects.toBeInstanceOf(SessionExpiredError)
      expect(sessionExpired()).toBe(true)
    })

    it('raises session-expired when the request was redirected to /login', async () => {
      mockFetch({ status: 200, redirected: true, url: 'http://localhost/login', contentType: 'application/json' })
      await expect(getJson('/x')).rejects.toBeInstanceOf(SessionExpiredError)
      expect(sessionExpired()).toBe(true)
    })

    it('raises session-expired on a bare 401 (You need to login)', async () => {
      mockFetch({ ok: false, status: 401 })
      await expect(getJson('/x')).rejects.toBeInstanceOf(SessionExpiredError)
      expect(sessionExpired()).toBe(true)
    })
  })

  describe('getFile', () => {
    it('returns the file the server sends', async () => {
      mockFetch({ contentType: 'text/csv; charset=utf-8', body: 'a;b' })
      const file = await getFile('/export/x.csv')

      expect(await file.blob.text()).toBe('a;b')
      expect(file.filename).toBe('export.csv')
    })

    it('names the file as the server does', async () => {
      mockFetch({ contentType: 'text/csv', disposition: 'attachment; filename="developer-2026-12.csv"', body: 'a;b' })

      expect((await getFile('/export/3')).filename).toBe('developer-2026-12.csv')
    })

    it.each([
      ["attachment; filename=max.m_ller.csv; filename*=UTF-8''max.m%C3%BCller.csv", 'max.müller.csv'],
      ["attachment; filename=plain.csv; filename*=UTF-8''broken%C3", 'plain.csv'],
      ['attachment; filename=2026_11_developer.xlsx', '2026_11_developer.xlsx'],
      ['attachment; filename="2026_11_dev;ops.xlsx"', '2026_11_dev;ops.xlsx'],
      ['attachment; filename="dev;ops-2026-12.csv"', 'dev;ops-2026-12.csv'],
      ['attachment; filename="\\"dev\\"-2026-12.csv"', '"dev"-2026-12.csv'],
      ['attachment; filename="2026_11_\\"dev\\".xlsx"', '2026_11_"dev".xlsx'],
    ])('reads the file name of %s', async (disposition, filename) => {
      mockFetch({ contentType: 'text/csv', disposition, body: 'a;b' })

      expect((await getFile('/export/3')).filename).toBe(filename)
    })

    it('passes the headers on, for what the server says about the file', async () => {
      mockFetch({ contentType: 'application/x-xlsx', ticketsWithoutTitle: '12', body: 'xlsx' })

      expect((await getFile('/controlling/export')).headers.get('X-Tickets-Without-Title')).toBe('12')
    })

    // A session waiting for its second factor is sent to the challenge page,
    // which must not be saved as the file.
    it('raises session-expired when the request was redirected to the 2FA challenge', async () => {
      mockFetch({ status: 200, redirected: true, url: 'http://localhost/2fa', contentType: 'text/html; charset=UTF-8', body: '<!doctype html>' })
      await expect(getFile('/export/x.csv')).rejects.toBeInstanceOf(SessionExpiredError)
      expect(sessionExpired()).toBe(true)
    })
  })

  describe('getFile refusals', () => {
    it('asks for a JSON refusal and gives its message', async () => {
      const fetchMock = mockFetch({ status: 502, body: '{"error":"Jira API error","message":"Could not read the label"}' })

      await expect(getFile('/controlling/export', 'The export failed.')).rejects.toMatchObject({ status: 502, message: 'Could not read the label' })
      expect(fetchMock.mock.calls[0]![1].headers.Accept).toContain('application/json')
    })

    it('gives the caller\'s text for a gateway\'s error page, never its HTML', async () => {
      mockFetch({ status: 504, contentType: 'text/html', body: '<html>504 Gateway Time-out</html>' })

      await expect(getFile('/controlling/export', 'The export failed.')).rejects.toMatchObject({ status: 504, message: 'The export failed.' })
    })

    it('gives the caller\'s text for an unexpected error, whose message is English for everybody', async () => {
      mockFetch({ status: 500, body: '{"error":"Internal server error","message":"An unexpected error occurred. Please try again later."}' })

      await expect(getFile('/controlling/export', 'Der Export ist fehlgeschlagen.')).rejects.toMatchObject({ status: 500, message: 'Der Export ist fehlgeschlagen.' })
    })

    it('is a JiraAuthorizationRequiredError, not a lost session, when Jira wants an authorization', async () => {
      mockFetch({ status: 401, body: '{"error":"Jira authentication required","redirect_url":"https://timetracker.example.test/connect"}' })

      await expect(getFile('/controlling/export')).rejects.toBeInstanceOf(JiraAuthorizationRequiredError)
      expect(sessionExpired()).toBe(false)
    })

    it('raises session-expired on a bare 401', async () => {
      mockFetch({ status: 401, contentType: 'text/plain', body: 'You need to login.' })

      await expect(getFile('/controlling/export')).rejects.toBeInstanceOf(SessionExpiredError)
      expect(sessionExpired()).toBe(true)
    })
  })

  describe('postForm', () => {
    it('url-encodes the body and posts as form-urlencoded', async () => {
      const fetchMock = mockFetch({ body: 'ok' })
      const result = await postForm('/p', { a: 1, b: 'x y' })

      expect(result).toBe('ok')
      const init = fetchMock.mock.calls[0]![1]
      expect(init.method).toBe('POST')
      expect(init.headers['Content-Type']).toBe('application/x-www-form-urlencoded')
      expect(String(init.body)).toBe('a=1&b=x+y')
    })

    it('throws ApiError carrying the response body on non-ok (the 422 contract)', async () => {
      mockFetch({ ok: false, status: 422, body: 'Start must be before end' })
      await expect(postForm('/p', {})).rejects.toMatchObject({ status: 422, message: 'Start must be before end' })
    })

    it('falls back to a status message when the error body is empty', async () => {
      mockFetch({ ok: false, status: 500, body: '' })
      await expect(postForm('/p', {})).rejects.toMatchObject({ message: '/p: HTTP 500' })
    })

    it('raises session-expired on a 401 (not a generic ApiError)', async () => {
      mockFetch({ ok: false, status: 401, body: 'You need to login.' })
      await expect(postForm('/p', {})).rejects.toBeInstanceOf(SessionExpiredError)
      expect(sessionExpired()).toBe(true)
    })
  })

  describe('postJson', () => {
    it('sends a JSON body and parses the JSON response', async () => {
      const fetchMock = mockFetch({ body: '{"id":7}' })
      const result = await postJson<{ id: number }>('/s', { name: 'x', active: true })

      expect(result).toEqual({ id: 7 })
      const init = fetchMock.mock.calls[0]![1]
      expect(init.headers['Content-Type']).toBe('application/json')
      expect(init.body).toBe('{"name":"x","active":true}')
    })

    it('returns null for an empty ok body', async () => {
      mockFetch({ status: 200, body: '' })
      await expect(postJson('/s', {})).resolves.toBeNull()
    })

    it('surfaces the {message} envelope from a non-ok JSON body', async () => {
      mockFetch({ ok: false, status: 409, body: '{"message":"Customer in use"}' })
      await expect(postJson('/s', {})).rejects.toMatchObject({ status: 409, message: 'Customer in use' })
    })

    it('surfaces a plain-text non-ok body verbatim', async () => {
      mockFetch({ ok: false, status: 422, body: 'business rule violated' })
      await expect(postJson('/s', {})).rejects.toMatchObject({ message: 'business rule violated' })
    })

    it('raises session-expired on a 401 (not a generic ApiError)', async () => {
      mockFetch({ ok: false, status: 401, body: 'You need to login.' })
      await expect(postJson('/s', {})).rejects.toBeInstanceOf(SessionExpiredError)
      expect(sessionExpired()).toBe(true)
    })

    it('raises session-expired (no navigation) when an ok response is not JSON', async () => {
      // A remembered session's mutation on a step-up endpoint can be bounced
      // through /login onto an HTML page other than /login — landing there
      // must raise the overlay, not feed HTML into JSON.parse (issue #587).
      mockFetch({ status: 200, redirected: true, url: 'http://localhost/ui/tracking', contentType: 'text/html', body: '<!doctype html>' })
      await expect(postJson('/s', {})).rejects.toBeInstanceOf(SessionExpiredError)
      expect(sessionExpired()).toBe(true)
    })
  })

  describe('postSignIn', () => {
    it('sends a JSON body and parses the JSON response', async () => {
      const fetchMock = mockFetch({ body: '{"ok":true,"redirect":"/"}' })

      await expect(postSignIn('/login/passkey', { id: 'a' })).resolves.toEqual({ ok: true, redirect: '/' })
      expect(fetchMock.mock.calls[0]![1].body).toBe('{"id":"a"}')
    })

    it('rejects a refused sign-in with an ApiError carrying the body, not a lost session', async () => {
      mockFetch({ ok: false, status: 401, body: '{"ok":false,"error":"passkey_authentication_failed","retryAfterMinutes":2}' })

      const caught: unknown = await postSignIn('/login/passkey', {}).catch((error: unknown) => error)

      expect(caught).toBeInstanceOf(ApiError)
      expect(caught).toMatchObject({ status: 401, body: { ok: false, error: 'passkey_authentication_failed', retryAfterMinutes: 2 } })
      expect(sessionExpired()).toBe(false)
    })

    it('rejects a refusal without a JSON body with an empty body', async () => {
      mockFetch({ ok: false, status: 500, contentType: 'text/html', body: '<html>' })

      await expect(postSignIn('/login/passkey', {})).rejects.toMatchObject({ status: 500, body: null })
    })
  })

  describe('a Jira 401 (#911)', () => {
    const jiraBody = JSON.stringify({
      error: 'Jira authentication required',
      message: '401 - Unauthorized. Please authorize: https://jira.example.com/authorize?oauth_token=t',
      redirect_url: 'https://jira.example.com/authorize?oauth_token=t',
    })

    it('is a JiraAuthorizationRequiredError, not a lost session (postJson)', async () => {
      mockFetch({ ok: false, status: 401, body: jiraBody })
      const error = await postJson('/s', {}).catch((caught: unknown) => caught)
      expect(error).toBeInstanceOf(JiraAuthorizationRequiredError)
      expect((error as JiraAuthorizationRequiredError).authorizeUrl).toBe('https://jira.example.com/authorize?oauth_token=t')
      expect(sessionExpired()).toBe(false)
    })

    it('is a JiraAuthorizationRequiredError, not a lost session (getJson)', async () => {
      mockFetch({ ok: false, status: 401, body: jiraBody })
      await expect(getJson('/x')).rejects.toBeInstanceOf(JiraAuthorizationRequiredError)
      expect(sessionExpired()).toBe(false)
    })

    it('is a JiraAuthorizationRequiredError, not a lost session (postForm)', async () => {
      mockFetch({ ok: false, status: 401, body: jiraBody })
      await expect(postForm('/p', {})).rejects.toBeInstanceOf(JiraAuthorizationRequiredError)
      expect(sessionExpired()).toBe(false)
    })

    it('keeps a JSON 401 without redirect_url a lost session', async () => {
      mockFetch({ ok: false, status: 401, body: '{"message":"Authentication required"}' })
      await expect(postJson('/s', {})).rejects.toBeInstanceOf(SessionExpiredError)
      expect(sessionExpired()).toBe(true)
    })

    it('shows a user-facing message through apiErrorMessage', () => {
      expect(apiErrorMessage(new JiraAuthorizationRequiredError('https://x'), 'fb')).not.toBe('fb')
    })
  })

  describe('apiErrorMessage', () => {
    it('returns the ApiError or ValidationError message, else the fallback', () => {
      expect(apiErrorMessage(new ApiError(400, 'nope'), 'fb')).toBe('nope')
      // A client-side ValidationError carries an already-localized, user-facing
      // message and is surfaced verbatim (e.g. the start ≥ end check, #441).
      expect(apiErrorMessage(new ValidationError('start before end'), 'fb')).toBe('start before end')
      // A plain Error may be technical → fall back rather than leak it.
      expect(apiErrorMessage(new Error('other'), 'fb')).toBe('fb')
      expect(apiErrorMessage('weird', 'fb')).toBe('fb')
    })
  })
})
