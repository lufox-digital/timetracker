/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { Show, type JSX } from 'solid-js'

// Only our own route at the end of the text becomes a link, so no name inside the
// text can lead anywhere else.
const CONNECT_ADDRESS = /\/jira\/connect\/\d+$/

/** A failure of the server, with the address that starts a Jira connection as a link. */
export function SyncFailureReason(props: { text: string }): JSX.Element {
  const address = (): string => CONNECT_ADDRESS.exec(props.text)?.[0] ?? ''

  return (
    <>
      {props.text.slice(0, props.text.length - address().length)}
      <Show when={address()}><a href={address()}>{address()}</a></Show>
    </>
  )
}
