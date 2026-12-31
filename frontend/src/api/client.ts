/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { setSessionExpired } from '../lib/session'
import { m } from '../paraglide/messages.js'

export class SessionExpiredError extends Error {
  constructor() {
    super('Session expired — re-login required')
    this.name = 'SessionExpiredError'
  }
}

/** A non-2xx response whose body is a (plain-text or JSON) error message. */
export class ApiError extends Error {
  constructor(
    public readonly status: number,
    message: string,
    /** The parsed JSON body of the refusal, where it had one (sendJson). */
    public readonly body?: unknown,
  ) {
    super(message)
    this.name = 'ApiError'
  }
}

/** Jira refused the user's token (#911): a 401 whose JSON body carries a
 *  `redirect_url` (App\EventSubscriber\ExceptionSubscriber) — the connect route
 *  for Jira Server/DC, the Atlassian authorize URL for Jira Cloud. The
 *  TimeTracker session is fine, so this must not raise the re-login overlay; the
 *  message points the user at the Settings "connect Jira" action. */
export class JiraAuthorizationRequiredError extends ApiError {
  constructor(public readonly authorizeUrl: string) {
    super(401, m.jira_auth_required())
    this.name = 'JiraAuthorizationRequiredError'
  }
}

/** A client-side validation failure whose message is already a user-facing,
 *  localized string (e.g. start ≥ end) and should be shown verbatim — unlike a
 *  raw Error, whose message may be technical (and must fall back instead). */
export class ValidationError extends Error {
  constructor(message: string) {
    super(message)
    this.name = 'ValidationError'
  }
}

/** The message from an ApiError or a client-side ValidationError (both already
 *  user-facing), or a fallback for any other (possibly technical) failure. */
export function apiErrorMessage(error: unknown, fallback: string): string {
  return error instanceof ApiError || error instanceof ValidationError ? error.message : fallback
}

// Raise the app-wide session-expired state — the shell shows an in-place re-login
// overlay over the dimmed page — instead of navigating to /login. A full redirect
// would unmount the SPA and discard the user's in-progress work (issue #408). The
// throw still rejects the in-flight call so callers don't proceed on null data and
// the query retry guard (App.tsx) halts retries while the overlay is up.
function raiseSessionExpired(): never {
  setSessionExpired(true)
  throw new SessionExpiredError()
}

// A lost session surfaces as a 401 (App\EventSubscriber\AccessDeniedSubscriber,
// "You need to login"). A request that ends on the /login page (HTML) means the
// same: fetch follows a redirect silently, detected here by the landed-on URL.
function landedOnLogin(response: Response): boolean {
  return response.redirected && new URL(response.url).pathname.startsWith('/login')
}

function sessionLost(response: Response): boolean {
  return landedOnLogin(response) || response.status === 401
}

// Runs before sessionLost(): a Jira 401 carries `redirect_url` in its JSON body,
// TimeTracker's own "You need to login" 401 does not.
async function rejectJiraAuthorization(response: Response): Promise<void> {
  if (response.status !== 401 || !(response.headers.get('content-type') ?? '').includes('json')) {
    return
  }
  let body: unknown
  try {
    body = JSON.parse(await response.clone().text())
  } catch {
    return
  }
  if (typeof body === 'object' && body !== null && 'redirect_url' in body
    && typeof body.redirect_url === 'string' && body.redirect_url !== '') {
    throw new JiraAuthorizationRequiredError(body.redirect_url)
  }
}

/** The {message} of a JSON error body, or undefined where the body has none. */
function jsonMessage(text: string): string | undefined {
  try {
    const parsed = JSON.parse(text) as { message?: unknown } | null

    return typeof parsed?.message === 'string' ? parsed.message : undefined
  } catch {
    return undefined
  }
}

export async function getJson<T>(
  path: string,
  params: Record<string, string | number> = {},
): Promise<T> {
  const url = new URL(path, window.location.origin)
  for (const [key, value] of Object.entries(params)) {
    url.searchParams.set(key, String(value))
  }

  const response = await fetch(url, {
    headers: { Accept: 'application/json' },
    credentials: 'same-origin',
  })

  await rejectJiraAuthorization(response)
  const contentType = response.headers.get('content-type') ?? ''
  if (sessionLost(response) || (response.ok && !contentType.includes('json'))) {
    raiseSessionExpired()
  }

  if (!response.ok) {
    throw new ApiError(response.status, `${path}: HTTP ${response.status}`)
  }

  return response.json() as Promise<T>
}

/**
 * The file name of a Content-Disposition header. A name outside ASCII is in
 * filename* (RFC 6266); fetch gives the bytes of the plain one as Latin-1.
 */
function attachmentName(disposition: string): string | undefined {
  const encoded = /filename\*=UTF-8''([^;]+)/i.exec(disposition)?.[1]
  if (encoded) {
    try {
      return decodeURIComponent(encoded)
    } catch {
      // Not decodable: the plain name remains.
    }
  }

  const quoted = /filename="((?:[^"\\]|\\.)*)"/i.exec(disposition)?.[1]

  return quoted ? quoted.replace(/\\(.)/g, '$1') : /filename=([^";]+)/i.exec(disposition)?.[1]
}

/**
 * GETs a file the server sends as an attachment (the worklog's CSV export, the
 * billing export). Fetched rather than navigated to, so an expired session
 * raises the in-place re-login like any data call, instead of the browser saving
 * the login page under the file's name. Returns the body, the server's file
 * name and the headers. A refusal carries the server's {message}, or failureText where the
 * answer has none (a gateway's error page) or a fixed English one (an unexpected error, 500).
 */
export async function getFile(path: string, failureText?: string): Promise<{ blob: Blob; filename: string; headers: Headers }> {
  const response = await fetch(new URL(path, window.location.origin), {
    // A refusal comes as JSON; the file itself has a type of its own.
    headers: { Accept: 'application/json, */*' },
    credentials: 'same-origin',
  })
  await rejectJiraAuthorization(response)
  // A page where a file is expected is where the firewall sent the request: the
  // login form, or the 2FA challenge of a session waiting for its second factor
  // (getJson's rule for an answer that is not JSON).
  if (sessionLost(response) || (response.ok && (response.headers.get('content-type') ?? '').includes('text/html'))) {
    raiseSessionExpired()
  }
  if (!response.ok) {
    const message = jsonMessage(await response.text())
    throw new ApiError(response.status, (response.status === 500 ? failureText : message) ?? message ?? failureText ?? `${path}: HTTP ${response.status}`)
  }
  const filename = attachmentName(response.headers.get('content-disposition') ?? '') ?? 'export.csv'

  return { blob: await response.blob(), filename, headers: response.headers }
}

/**
 * POSTs application/x-www-form-urlencoded — the shape every legacy data
 * endpoint reads ($request->request, no #[MapRequestPayload]). Returns the raw
 * text body so callers can handle both JSON ({success,...}) and plain-text
 * (bulk-entry) contracts; HTTP 422 carries the validation message as the body.
 */
export async function postForm(
  path: string,
  params: Record<string, string | number>,
): Promise<string> {
  const body = new URLSearchParams()
  for (const [key, value] of Object.entries(params)) {
    body.set(key, String(value))
  }

  const response = await fetch(path, {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    credentials: 'same-origin',
    body,
  })

  await rejectJiraAuthorization(response)
  if (sessionLost(response)) {
    raiseSessionExpired()
  }

  const text = await response.text()
  if (!response.ok) {
    throw new ApiError(response.status, text || `${path}: HTTP ${response.status}`)
  }

  return text
}

/**
 * POSTs a typed JSON body — the admin save/delete endpoints bind it via
 * Symfony #[MapRequestPayload], which keeps booleans/arrays/ints typed (form
 * encoding would flatten them). On a non-2xx the body is either an
 * App\Response\Error envelope ({message}) or a plain-text business-rule
 * message; both are surfaced as ApiError.message.
 */
export function postJson<T = unknown>(
  path: string,
  payload: Record<string, unknown>,
): Promise<T> {
  return sendJson<T>('POST', path, payload)
}

/**
 * POSTs a sign-in (the passkey assertion). Its 401 is the refused sign-in, not
 * a lost session: it rejects with an ApiError that carries the parsed body
 * (e.g. the throttle's wait, App\Security\LoginThrottleWait) and leaves the
 * re-login state alone, where postJson would raise the session-expired overlay.
 */
export async function postSignIn<T = unknown>(path: string, payload: Record<string, unknown>): Promise<T> {
  const response = await fetch(path, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    credentials: 'same-origin',
    body: JSON.stringify(payload),
  })
  const text = await response.text()
  let body: unknown = null
  try {
    body = text ? JSON.parse(text) : null
  } catch {
    // Not JSON: the refusal carries no details.
  }
  if (!response.ok) {
    throw new ApiError(response.status, `${path}: HTTP ${response.status}`, body)
  }

  return body as T
}

/**
 * PUTs a typed JSON body — the idempotent counterpart to {@link postJson} for
 * the v2 endpoints that model a set/replace (e.g. the worklog-sync preferences).
 * Same #[MapRequestPayload] binding and error contract as postJson.
 */
export function putJson<T = unknown>(
  path: string,
  payload: Record<string, unknown>,
): Promise<T> {
  return sendJson<T>('PUT', path, payload)
}

/**
 * PATCHes a typed JSON body — partial updates on the v2 endpoints
 * ("not sent = unchanged", e.g. /api/v2/settings). Same #[MapRequestPayload]
 * binding and error contract as postJson.
 */
export function patchJson<T = unknown>(
  path: string,
  payload: Record<string, unknown>,
): Promise<T> {
  return sendJson<T>('PATCH', path, payload)
}

async function sendJson<T>(
  method: 'POST' | 'PUT' | 'PATCH',
  path: string,
  payload: Record<string, unknown>,
): Promise<T> {
  const response = await fetch(path, {
    method,
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    credentials: 'same-origin',
    body: JSON.stringify(payload),
  })

  // Same content-type fallback as getJson: an auth bounce can land on an ok
  // HTML page other than /login (every JSON endpoint answers JSON), and
  // feeding that into JSON.parse below would bury the step-up behind a
  // SyntaxError instead of raising the re-login overlay (#587).
  await rejectJiraAuthorization(response)
  const contentType = response.headers.get('content-type') ?? ''
  if (sessionLost(response) || (response.ok && !contentType.includes('json'))) {
    raiseSessionExpired()
  }

  const text = await response.text()
  if (!response.ok) {
    // A body without a {message} is plain text — use it verbatim.
    throw new ApiError(response.status, (jsonMessage(text) ?? text) || `${path}: HTTP ${response.status}`)
  }

  return (text ? JSON.parse(text) : null) as T
}

/**
 * POSTs multipart/form-data (a file upload and/or plain fields) — the browser
 * sets the Content-Type with boundary, so it is left off here. Reads
 * `$request->files`/`$request->request` server-side. Returns the raw text body
 * (JSON envelope or plain-text message), like postForm.
 */
export async function postMultipart(path: string, form: FormData): Promise<string> {
  const response = await fetch(path, {
    method: 'POST',
    headers: { Accept: 'application/json' },
    credentials: 'same-origin',
    body: form,
  })

  await rejectJiraAuthorization(response)
  if (sessionLost(response)) {
    raiseSessionExpired()
  }

  const text = await response.text()
  if (!response.ok) {
    // A body without a {message} is plain text — use it verbatim.
    throw new ApiError(response.status, (jsonMessage(text) ?? text) || `${path}: HTTP ${response.status}`)
  }

  return text
}
