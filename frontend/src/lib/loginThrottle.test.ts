/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { describe, expect, it } from 'vitest'

import { m } from '../paraglide/messages.js'
import { loginThrottleMessage } from './loginThrottle'

describe('loginThrottleMessage', () => {
  it('words the wait of a throttled login', () => {
    expect(loginThrottleMessage({ ok: false, retryAfterMinutes: 3 })).toBe('Too many failed login attempts, please try again in 3 minutes.')
    expect(loginThrottleMessage({ ok: false, retryAfterMinutes: 1 })).toBe('Too many failed login attempts, please try again in 1 minute.')
  })

  it('says "later" when the server names no wait', () => {
    expect(loginThrottleMessage({ ok: false, retryAfterMinutes: null })).toBe('Too many failed login attempts, please try again later.')
  })

  it('is null for any other refusal', () => {
    expect(loginThrottleMessage(null)).toBeNull()
    expect(loginThrottleMessage('Authentication failed. Please check your credentials.')).toBeNull()
    expect(loginThrottleMessage({ ok: false, error: 'Authentication failed. Please check your credentials.' })).toBeNull()
  })
})

// The wording follows Symfony's security catalogue (security.<locale>.xlf of
// symfony/security-core), which the no-JS login page renders.
describe('login_throttled in every shipped locale', () => {
  it.each([
    ['en', 1, "Too many failed login attempts, please try again in 1 minute."],
    ['en', 5, "Too many failed login attempts, please try again in 5 minutes."],
    ['de', 1, "Zu viele fehlgeschlagene Anmeldeversuche, bitte versuchen Sie es in einer Minute noch einmal."],
    ['de', 5, "Zu viele fehlgeschlagene Anmeldeversuche, bitte versuchen Sie es in 5 Minuten noch einmal."],
    ['es', 1, "Demasiados intentos fallidos de inicio de sesión, inténtelo de nuevo en 1 minuto."],
    ['es', 5, "Demasiados intentos fallidos de inicio de sesión, inténtelo de nuevo en 5 minutos."],
    ['fr', 1, "Plusieurs tentatives de connexion ont échoué, veuillez réessayer dans 1 minute."],
    ['fr', 5, "Trop de tentatives de connexion échouées, veuillez réessayer dans 5 minutes."],
    ['ru', 1, "Слишком много неудачных попыток входа, повторите попытку через 1 минуту."],
    ['ru', 3, "Слишком много неудачных попыток входа, повторите попытку через 3 минуты."],
    ['ru', 5, "Слишком много неудачных попыток входа, повторите попытку через 5 минут."],
  ] as const)('%s, %i minute(s)', (locale, minutes, text) => {
    expect(m.login_throttled({ minutes }, { locale })).toBe(text)
  })

  it.each([
    ['en', "Too many failed login attempts, please try again later."],
    ['de', "Zu viele fehlgeschlagene Anmeldeversuche, bitte versuchen Sie es später noch einmal."],
    ['es', "Demasiados intentos fallidos de inicio de sesión, inténtelo de nuevo más tarde."],
    ['fr', "Plusieurs tentatives de connexion ont échoué, veuillez réessayer plus tard."],
    ['ru', "Слишком много неудачных попыток входа, пожалуйста, попробуйте позже."],
  ] as const)('%s, no wait named', (locale, text) => {
    expect(m.login_throttled_later({}, { locale })).toBe(text)
  })
})
