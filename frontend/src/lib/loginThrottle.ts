/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { m } from '../paraglide/messages.js'

/**
 * The message for a throttled login, or null for any other refusal.
 *
 * The server sends the wait as a number (`retryAfterMinutes`,
 * App\Security\LoginThrottleWait) and the form words it in its own language:
 * an XHR login is anonymous, so a server-side text would follow the request's
 * locale, not the language the form is shown in.
 */
export function loginThrottleMessage(body: unknown): string | null {
  if (typeof body !== 'object' || body === null || !('retryAfterMinutes' in body)) {
    return null
  }
  const minutes = body.retryAfterMinutes

  return typeof minutes === 'number' && minutes > 0 ? m.login_throttled({ minutes }) : m.login_throttled_later()
}
