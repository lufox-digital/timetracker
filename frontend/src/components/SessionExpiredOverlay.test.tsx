/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { cleanup, fireEvent, render, screen, waitFor } from '@solidjs/testing-library'
import { QueryClient, QueryClientProvider, useQuery } from '@tanstack/solid-query'
import { createSignal, For, Show } from 'solid-js'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { ApiError } from '../api/client'

// Passkeys (WebAuthn) — unsupported in jsdom; stub so the explicit button can be
// exercised. The default keeps the button hidden (passkeysSupported → false),
// matching real jsdom, so the password/2FA tests behave exactly as before.
const passkeysSupported = vi.fn(() => false)
const passkeyAutofillSupported = vi.fn(() => Promise.resolve(false))
const loginWithPasskey = vi.fn<(...args: unknown[]) => Promise<string>>(() => Promise.resolve('/'))
const loginWithLegacyPasskey = vi.fn<(...args: unknown[]) => Promise<string>>(() => Promise.resolve('/'))
const loginWithPasskeyAutofill = vi.fn<(...args: unknown[]) => Promise<string>>(() => Promise.resolve('/'))
const cancelPasskeyCeremony = vi.fn()

vi.mock('../lib/passkeys', async () => ({
  // The real message helper; only the ceremonies are stubbed.
  passkeyRequiredMessage: (await vi.importActual<typeof import('../lib/passkeys')>('../lib/passkeys')).passkeyRequiredMessage,
  passkeysSupported: () => passkeysSupported(),
  passkeyAutofillSupported: () => passkeyAutofillSupported(),
  loginWithPasskey: (...args: unknown[]) => loginWithPasskey(...args),
  loginWithLegacyPasskey: (...args: unknown[]) => loginWithLegacyPasskey(...args),
  loginWithPasskeyAutofill: (...args: unknown[]) => loginWithPasskeyAutofill(...args),
  cancelPasskeyCeremony: () => cancelPasskeyCeremony(),
}))

const { SessionExpiredOverlay } = await import('./SessionExpiredOverlay')

beforeEach(() => {
  // Reset call history too (the overlay calls cancelPasskeyCeremony on every
  // teardown, so counts would accumulate across tests otherwise).
  passkeysSupported.mockReset().mockReturnValue(false)
  passkeyAutofillSupported.mockReset().mockResolvedValue(false)
  loginWithPasskey.mockReset().mockResolvedValue('/')
  loginWithPasskeyAutofill.mockReset().mockResolvedValue('/')
  cancelPasskeyCeremony.mockClear()
})

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

// Stub the re-login XHR; the body is read as JSON ({ok}).
function mockLoginFetch(ok: boolean): ReturnType<typeof vi.fn> {
  const fetchMock = vi.fn().mockResolvedValue({
    ok,
    status: ok ? 200 : 401,
    json: async () => ({ ok }),
  })
  vi.stubGlobal('fetch', fetchMock)

  return fetchMock
}

// The password POST (→ /login) reports 2FA required; the code POST (→ /2fa_check)
// yields codeOk. Mirrors the JSON contract of TwoFactorJsonRequired/SuccessHandler.
function mockTwoFactorFetch(codeOk: boolean): ReturnType<typeof vi.fn> {
  const fetchMock = vi.fn().mockImplementation((url: string) =>
    Promise.resolve(
      String(url) === '/2fa_check'
        ? { ok: codeOk, status: codeOk ? 200 : 401, json: async () => ({ ok: codeOk }) }
        : { ok: false, status: 401, json: async () => ({ ok: false, twoFactorRequired: true }) },
    ),
  )
  vi.stubGlobal('fetch', fetchMock)

  return fetchMock
}

describe('SessionExpiredOverlay', () => {
  it('re-logs in via XHR with the LoginForm contract and calls onSuccess on {ok:true}', async () => {
    const fetchMock = mockLoginFetch(true)
    const onSuccess = vi.fn()
    render(() => <SessionExpiredOverlay onSuccess={onSuccess} />)

    expect(screen.getByText('Session expired')).toBeInTheDocument()
    // Username pre-filled from APP_CONFIG.userName (test setup = 'unittest').
    expect((screen.getByLabelText('Username') as HTMLInputElement).value).toBe('unittest')

    fireEvent.input(screen.getByLabelText('Password'), { target: { value: 'secret' } })
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }))

    await waitFor(() => expect(onSuccess).toHaveBeenCalledTimes(1))
    const [url, init] = fetchMock.mock.calls[0]!
    expect(url).toBe('/login')
    expect(init.method).toBe('POST')
    expect(init.headers['X-Requested-With']).toBe('XMLHttpRequest')
    const body = String(init.body)
    expect(body).toContain('_username=unittest')
    expect(body).toContain('_password=secret')
    expect(body).toContain('_csrf_token=test-csrf-token')
  })

  it('clears a legacy-passkey notice of the expired session after a password re-login', async () => {
    const { legacyPasskeyNotice, setLegacyPasskeyNotice } = await import('../lib/legacyPasskeyNotice')
    setLegacyPasskeyNotice({ rpId: 'tt.example.com', deadline: null })
    mockLoginFetch(true)
    const onSuccess = vi.fn()
    render(() => <SessionExpiredOverlay onSuccess={onSuccess} />)

    fireEvent.input(screen.getByLabelText('Password'), { target: { value: 'secret' } })
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }))

    await waitFor(() => expect(onSuccess).toHaveBeenCalledTimes(1))
    expect(legacyPasskeyNotice()).toBeNull()
  })

  it('shows an inline error and does not call onSuccess on {ok:false}', async () => {
    mockLoginFetch(false)
    const onSuccess = vi.fn()
    render(() => <SessionExpiredOverlay onSuccess={onSuccess} />)

    fireEvent.input(screen.getByLabelText('Password'), { target: { value: 'wrong' } })
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }))

    await waitFor(() => expect(screen.getByRole('alert')).toBeInTheDocument())
    expect(onSuccess).not.toHaveBeenCalled()
  })

  it('tells the user to sign in with the passkey on {passkeyRequired:true}', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: false,
      status: 401,
      json: async () => ({ ok: false, error: 'Sign in with your passkey.', passkeyRequired: true }),
    }))
    const onSuccess = vi.fn()
    render(() => <SessionExpiredOverlay onSuccess={onSuccess} />)

    fireEvent.input(screen.getByLabelText('Password'), { target: { value: 'secret' } })
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }))

    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('This account signs in with its passkey'))
    expect(onSuccess).not.toHaveBeenCalled()
  })

  it('does not blame the password on {passwordLoginUnavailable:true}', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: false,
      status: 401,
      json: async () => ({ ok: false, error: 'Signing in with a password is not possible at the moment.', passwordLoginUnavailable: true }),
    }))
    const onSuccess = vi.fn()
    render(() => <SessionExpiredOverlay onSuccess={onSuccess} />)

    fireEvent.input(screen.getByLabelText('Password'), { target: { value: 'secret' } })
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }))

    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Your username and password are not the cause. Please contact your administrator.'))
    expect(onSuccess).not.toHaveBeenCalled()
  })

  it('offers a full-page login fallback link', () => {
    mockLoginFetch(true)
    render(() => <SessionExpiredOverlay onSuccess={vi.fn()} />)
    const link = screen.getByRole('link', { name: /login page/i })
    expect(link.getAttribute('href')).toBe('/login')
  })

  it('treats a 2FA-required password as success: swaps to the code step, then resumes on a valid code', async () => {
    // Regression: a correct LDAP password on a TOTP-enrolled account was mislabelled
    // "login failed" because the overlay had no twoFactorRequired branch.
    const fetchMock = mockTwoFactorFetch(true)
    const onSuccess = vi.fn()
    render(() => <SessionExpiredOverlay onSuccess={onSuccess} />)

    fireEvent.input(screen.getByLabelText('Password'), { target: { value: 'ldap-pass' } })
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }))

    // Password accepted → code step appears; no error, no premature resume.
    await waitFor(() => expect(screen.getByLabelText('Verification code')).toBeInTheDocument())
    expect(onSuccess).not.toHaveBeenCalled()
    expect(screen.queryByRole('alert')).toBeNull()

    fireEvent.input(screen.getByLabelText('Verification code'), { target: { value: '123456' } })
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }))

    await waitFor(() => expect(onSuccess).toHaveBeenCalledTimes(1))
    const [codeUrl, codeInit] = fetchMock.mock.calls[1]!
    expect(codeUrl).toBe('/2fa_check')
    expect(String(codeInit.body)).toContain('_auth_code=123456')
  })

  it('surfaces a 2FA code error without resuming', async () => {
    mockTwoFactorFetch(false)
    const onSuccess = vi.fn()
    render(() => <SessionExpiredOverlay onSuccess={onSuccess} />)

    fireEvent.input(screen.getByLabelText('Password'), { target: { value: 'ldap-pass' } })
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }))
    await waitFor(() => expect(screen.getByLabelText('Verification code')).toBeInTheDocument())

    fireEvent.input(screen.getByLabelText('Verification code'), { target: { value: '000000' } })
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }))

    await waitFor(() => expect(screen.getByRole('alert')).toBeInTheDocument())
    expect(onSuccess).not.toHaveBeenCalled()
  })

  it('hides the passkey button when WebAuthn is unsupported', () => {
    // passkeysSupported defaults to false (jsdom parity).
    render(() => <SessionExpiredOverlay onSuccess={vi.fn()} />)
    expect(screen.queryByRole('button', { name: 'Sign in with a passkey' })).toBeNull()
  })

  it('offers a passkey button that resumes in place on success', async () => {
    passkeysSupported.mockReturnValue(true)
    loginWithPasskey.mockResolvedValue('/ui/tracking')
    const onSuccess = vi.fn()
    render(() => <SessionExpiredOverlay onSuccess={onSuccess} />)

    fireEvent.click(screen.getByRole('button', { name: 'Sign in with a passkey' }))

    await waitFor(() => expect(onSuccess).toHaveBeenCalledTimes(1))
    expect(loginWithPasskey).toHaveBeenCalledTimes(1)
    // Mirrors the overlay's password path (which sends no _remember_me): the
    // overlay only shows when no valid REMEMBERME cookie exists, so a re-login
    // must not silently grant a 30-day cookie the user never opted into (#587).
    const remember = loginWithPasskey.mock.calls[0]![0] as () => boolean
    expect(remember()).toBe(false)
  })

  it('surfaces an inline error when the passkey ceremony fails, without resuming', async () => {
    passkeysSupported.mockReturnValue(true)
    loginWithPasskey.mockRejectedValue(new Error('user dismissed'))
    const onSuccess = vi.fn()
    render(() => <SessionExpiredOverlay onSuccess={onSuccess} />)

    fireEvent.click(screen.getByRole('button', { name: 'Sign in with a passkey' }))

    await waitFor(() => expect(screen.getByRole('alert')).toBeInTheDocument())
    expect(onSuccess).not.toHaveBeenCalled()
  })

  it('starts passkey autofill (conditional UI) on mount and resumes in place when one is picked', async () => {
    passkeyAutofillSupported.mockResolvedValue(true)
    loginWithPasskeyAutofill.mockResolvedValue('/ui/tracking')
    const onSuccess = vi.fn()
    render(() => <SessionExpiredOverlay onSuccess={onSuccess} />)

    await waitFor(() => expect(loginWithPasskeyAutofill).toHaveBeenCalledTimes(1))
    await waitFor(() => expect(onSuccess).toHaveBeenCalledTimes(1))
  })

  it('tears down the passkey autofill ceremony on unmount', async () => {
    passkeyAutofillSupported.mockResolvedValue(true)
    // Never resolves — the background ceremony stays pending until torn down.
    loginWithPasskeyAutofill.mockReturnValue(new Promise<string>(() => {}))
    const { unmount } = render(() => <SessionExpiredOverlay onSuccess={vi.fn()} />)

    await waitFor(() => expect(loginWithPasskeyAutofill).toHaveBeenCalled())
    unmount()
    expect(cancelPasskeyCeremony).toHaveBeenCalled()
  })

  it('hands the focus back to the element that held it once the overlay is gone', async () => {
    const before = document.createElement('button')
    before.textContent = 'Was focused'
    document.body.append(before)
    before.focus()
    const [shown, setShown] = createSignal(true)
    render(() => <Show when={shown()}><SessionExpiredOverlay onSuccess={vi.fn()} /></Show>)
    await waitFor(() => expect(document.activeElement).not.toBe(before))

    setShown(false)
    await waitFor(() => expect(document.activeElement).toBe(before))
    before.remove()
  })

  it('falls back to the main region when the element that held the focus is gone', async () => {
    const main = document.createElement('main')
    main.id = 'main-content'
    main.tabIndex = -1
    const before = document.createElement('button')
    main.append(before)
    document.body.append(main)
    before.focus()
    const [shown, setShown] = createSignal(true)
    render(() => <Show when={shown()}><SessionExpiredOverlay onSuccess={vi.fn()} /></Show>)
    await waitFor(() => expect(document.activeElement).not.toBe(before))

    // The resumed page re-renders and replaces the control the user was on.
    before.remove()
    setShown(false)
    await waitFor(() => expect(document.activeElement).toBe(main))
    main.remove()
  })

  it('finds a grid cell control again after the refetch onSuccess starts has rendered its row anew', async () => {
    mockLoginFetch(true)
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    let loads = 0
    // Like the worklog: every load returns new row objects, so <For> renders the
    // rows anew and the control that held the focus is detached. The refetch lands
    // after the overlay is gone.
    const loadRows = async (): Promise<{ id: number }[]> => {
      loads += 1
      if (loads > 1) {
        await new Promise((resolve) => setTimeout(resolve, 30))
      }

      return [{ id: 7 }]
    }
    const Rows = () => {
      const rows = useQuery(() => ({ queryKey: ['rows'], queryFn: loadRows }))
      return (
        <table><tbody><For each={rows.data ?? []}>{(row) => (
          <tr><td data-row-id={String(row.id)} data-col-key="actions"><button type="button">Other</button><button type="button">Row actions</button></td></tr>
        )}</For></tbody></table>
      )
    }
    const [shown, setShown] = createSignal(false)
    render(() => (
      <QueryClientProvider client={queryClient}>
        <Rows />
        <Show when={shown()}><SessionExpiredOverlay onSuccess={() => { setShown(false); return queryClient.invalidateQueries() }} /></Show>
      </QueryClientProvider>
    ))
    const before = await screen.findByRole('button', { name: 'Row actions' })
    before.focus()
    setShown(true)
    fireEvent.input(await screen.findByLabelText('Password'), { target: { value: 'secret' } })
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }))

    await waitFor(() => expect(loads).toBe(2))
    await waitFor(() => expect(before.isConnected).toBe(false))
    await waitFor(() => expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Row actions' })))
    queryClient.clear()
  })

  it('passes an AbortSignal to the autofill ceremony so it can be aborted', async () => {
    passkeyAutofillSupported.mockResolvedValue(true)
    loginWithPasskeyAutofill.mockReturnValue(new Promise<string>(() => {}))
    render(() => <SessionExpiredOverlay onSuccess={vi.fn()} />)

    await waitFor(() => expect(loginWithPasskeyAutofill).toHaveBeenCalled())
    const [remember, signal] = loginWithPasskeyAutofill.mock.calls[0]!
    expect(signal).toBeInstanceOf(AbortSignal)
    // Same remember-me parity as the explicit passkey button (#587).
    expect((remember as () => boolean)()).toBe(false)
  })

  it('tears down the autofill when switching to the 2FA code step', async () => {
    passkeyAutofillSupported.mockResolvedValue(true)
    loginWithPasskeyAutofill.mockReturnValue(new Promise<string>(() => {}))
    mockTwoFactorFetch(true) // password accepted → 2FA required
    render(() => <SessionExpiredOverlay onSuccess={vi.fn()} />)
    await waitFor(() => expect(loginWithPasskeyAutofill).toHaveBeenCalled())

    fireEvent.input(screen.getByLabelText('Password'), { target: { value: 'ldap-pass' } })
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }))

    // Entering the code phase must abort the pending autofill (cancelCeremony),
    // so a late passkey pick can't resume the session mid-2FA.
    await waitFor(() => expect(screen.getByLabelText('Verification code')).toBeInTheDocument())
    expect(cancelPasskeyCeremony).toHaveBeenCalled()
  })
})

// While a request runs the sign-in buttons carry aria-disabled, never the
// disabled attribute: disabling the button that holds the keyboard focus drops
// the focus to <body> (WCAG 2.4.3), the same defect the /login form had. The
// handlers ignore a second activation instead.
describe('SessionExpiredOverlay while a request runs', () => {
  function pendingResponse(): { promise: Promise<unknown>; release: (value: unknown) => void } {
    let release!: (value: unknown) => void
    const promise = new Promise((resolve) => {
      release = resolve
    })

    return { promise, release }
  }

  it('keeps the submit and passkey buttons enabled but aria-disabled during the password POST', async () => {
    passkeysSupported.mockReturnValue(true)
    const pending = pendingResponse()
    const fetchMock = vi.fn().mockReturnValue(pending.promise)
    vi.stubGlobal('fetch', fetchMock)
    render(() => <SessionExpiredOverlay onSuccess={vi.fn()} />)

    fireEvent.input(screen.getByLabelText('Password'), { target: { value: 'secret' } })
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }))

    const submit = await screen.findByRole('button', { name: 'Signing in…' })
    const passkey = screen.getByRole('button', { name: 'Sign in with a passkey' })
    for (const button of [submit, passkey]) {
      expect(button).toHaveAttribute('aria-disabled', 'true')
      expect(button).not.toBeDisabled()
    }

    // A second activation of either button starts nothing.
    fireEvent.click(submit)
    fireEvent.click(passkey)
    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(loginWithPasskey).not.toHaveBeenCalled()

    pending.release({ ok: false, status: 401, json: async () => ({ ok: false }) })
    await waitFor(() => expect(screen.getByRole('button', { name: 'Sign in' })).not.toHaveAttribute('aria-disabled'))
  })

  it('keeps the Verify button enabled but aria-disabled during the code POST', async () => {
    const pending = pendingResponse()
    const fetchMock = vi.fn().mockImplementation((url: string) =>
      String(url) === '/2fa_check'
        ? pending.promise
        : Promise.resolve({ ok: false, status: 401, json: async () => ({ ok: false, twoFactorRequired: true }) }),
    )
    vi.stubGlobal('fetch', fetchMock)
    render(() => <SessionExpiredOverlay onSuccess={vi.fn()} />)

    fireEvent.input(screen.getByLabelText('Password'), { target: { value: 'secret' } })
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }))
    fireEvent.input(await screen.findByLabelText('Verification code'), { target: { value: '123456' } })
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }))

    const verify = await screen.findByRole('button', { name: 'Signing in…' })
    expect(verify).toHaveAttribute('aria-disabled', 'true')
    expect(verify).not.toBeDisabled()

    fireEvent.click(verify)
    expect(fetchMock.mock.calls.filter(([url]) => String(url) === '/2fa_check')).toHaveLength(1)

    pending.release({ ok: false, status: 401, json: async () => ({ ok: false }) })
    await waitFor(() => expect(screen.getByRole('button', { name: 'Verify' })).not.toHaveAttribute('aria-disabled'))
  })

  it('keeps the submit button enabled but aria-disabled during a passkey sign-in', async () => {
    passkeysSupported.mockReturnValue(true)
    const pending = pendingResponse()
    loginWithPasskey.mockReturnValue(pending.promise as Promise<string>)
    const fetchMock = mockLoginFetch(false)
    render(() => <SessionExpiredOverlay onSuccess={vi.fn()} />)

    const passkey = screen.getByRole('button', { name: 'Sign in with a passkey' })
    fireEvent.click(passkey)

    const submit = await screen.findByRole('button', { name: 'Signing in…' })
    for (const button of [submit, passkey]) {
      expect(button).toHaveAttribute('aria-disabled', 'true')
      expect(button).not.toBeDisabled()
    }
    fireEvent.click(passkey)
    fireEvent.input(screen.getByLabelText('Password'), { target: { value: 'secret' } })
    fireEvent.click(submit)
    expect(loginWithPasskey).toHaveBeenCalledTimes(1)
    expect(fetchMock).not.toHaveBeenCalled()

    pending.release('/')
  })
})

// The JSON body of a throttled login (App\Security\LoginThrottleWait): the wait
// is a number, worded by the form in the language it is shown in.
const THROTTLED = {
  ok: false,
  error: 'Too many failed login attempts, please try again in %minutes% minutes.',
  retryAfterMinutes: 3,
}
const THROTTLED_TEXT = 'Too many failed login attempts, please try again in 3 minutes.'
// What the passkey sign-in rejects with when the throttle refuses it.
const throttledPasskey = () => new ApiError(401, '/login/passkey: HTTP 401', { ok: false, error: 'passkey_authentication_failed', retryAfterMinutes: 2 })
const THROTTLED_PASSKEY_TEXT = 'Too many failed login attempts, please try again in 2 minutes.'

describe('SessionExpiredOverlay when the login is throttled', () => {
  it('words the wait the server names, not the credentials hint', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false, status: 401, json: async () => THROTTLED }))
    render(() => <SessionExpiredOverlay onSuccess={vi.fn()} />)

    fireEvent.input(screen.getByLabelText('Password'), { target: { value: 'secret' } })
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }))

    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent(THROTTLED_TEXT))
  })

  it('words the wait in the language of the overlay, not of the request', async () => {
    // The anonymous re-login request carries no saved user locale, so a
    // server-side sentence came out German for an English user.
    const germanSentence = 'Zu viele fehlgeschlagene Anmeldeversuche, bitte versuchen Sie es in 3 Minuten noch einmal.'
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false, status: 401, json: async () => ({ ...THROTTLED, message: germanSentence }) }))
    render(() => <SessionExpiredOverlay onSuccess={vi.fn()} />)

    fireEvent.input(screen.getByLabelText('Password'), { target: { value: 'secret' } })
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }))

    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent(THROTTLED_TEXT))
    expect(screen.getByRole('alert')).not.toHaveTextContent(germanSentence)
  })

  it('shows the wait at the code step', async () => {
    vi.stubGlobal('fetch', vi.fn().mockImplementation((url: string) =>
      Promise.resolve(
        String(url) === '/2fa_check'
          ? { ok: false, status: 401, json: async () => THROTTLED }
          : { ok: false, status: 401, json: async () => ({ ok: false, twoFactorRequired: true }) },
      ),
    ))
    render(() => <SessionExpiredOverlay onSuccess={vi.fn()} />)

    fireEvent.input(screen.getByLabelText('Password'), { target: { value: 'secret' } })
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }))
    fireEvent.input(await screen.findByLabelText('Verification code'), { target: { value: '123456' } })
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }))

    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent(THROTTLED_TEXT))
  })

  it('shows the wait when the throttle refuses a passkey sign-in', async () => {
    passkeysSupported.mockReturnValue(true)
    loginWithPasskey.mockRejectedValue(throttledPasskey())
    render(() => <SessionExpiredOverlay onSuccess={vi.fn()} />)

    fireEvent.click(screen.getByRole('button', { name: 'Sign in with a passkey' }))

    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent(THROTTLED_PASSKEY_TEXT))
  })

  it('shows the wait when the throttle refuses a passkey picked from autofill', async () => {
    passkeyAutofillSupported.mockResolvedValue(true)
    loginWithPasskeyAutofill.mockRejectedValue(throttledPasskey())
    render(() => <SessionExpiredOverlay onSuccess={vi.fn()} />)

    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent(THROTTLED_PASSKEY_TEXT))
  })
})
