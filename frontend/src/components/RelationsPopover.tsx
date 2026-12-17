/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { Popover } from '@ark-ui/solid/popover'
import { A } from '@solidjs/router'
import { For, Show } from 'solid-js'
import { Portal } from 'solid-js/web'

import { RELATIONS_KEY } from '../admin/pages'
import { type Concept, conceptLabel, DELETE_OUTCOMES, DELETE_RULES, PAGE_RELATIONS } from '../admin/relations'
import { m } from '../paraglide/messages.js'

function Row(props: Readonly<{ label: string; concepts: readonly Concept[] }>) {
  return (
    <div class="relations-row">
      <dt>{props.label}</dt>
      <dd>{props.concepts.length > 0 ? props.concepts.map(conceptLabel).join(', ') : m.relations_nothing()}</dd>
    </div>
  )
}

/**
 * The relations of one master-data page: what its records need, what they affect
 * and what a delete does. A popover, so opening it never moves the grid below the
 * toolbar. The full picture is on the Relationships page.
 */
export function RelationsPopover(props: Readonly<{ entity: string }>) {
  const page = () => PAGE_RELATIONS.get(props.entity)
  const rules = () => DELETE_RULES.get(props.entity as Concept)
  const outcomes = () => DELETE_OUTCOMES.flatMap(({ key, label }) => {
    const concepts = rules()?.[key].map((rule) => rule.concept) ?? []

    return concepts.length > 0 ? [{ label, concepts }] : []
  })

  return (
    <Show when={page()}>
      {(relations) => (
        <Popover.Root lazyMount unmountOnExit>
          <Popover.Trigger type="button" class="action-button">
            {m.relations_title()}
          </Popover.Trigger>
          <Portal>
            <Popover.Positioner>
              <Popover.Content class="help-popover relations-popover">
                <Popover.Title class="help-popover-title">{relations().title()}: {m.relations_title()}</Popover.Title>
                <dl class="relations-list">
                  <Row label={m.relations_needs()} concepts={relations().needs} />
                  <Row label={m.relations_affects()} concepts={relations().affects} />
                </dl>
                <Show when={relations().note}>{(note) => <p>{note()()}</p>}</Show>
                <p class="relations-subheading">{m.relations_delete_heading()}</p>
                <Show when={outcomes().length > 0} fallback={<p>{m.relations_no_delete_effect()}</p>}>
                  <dl class="relations-list">
                    <For each={outcomes()}>{(outcome) => <Row label={outcome.label()} concepts={outcome.concepts} />}</For>
                  </dl>
                </Show>
                <A class="relations-all" href={`/admin/${RELATIONS_KEY}`}>{m.relations_show_all()}</A>
              </Popover.Content>
            </Popover.Positioner>
          </Portal>
        </Popover.Root>
      )}
    </Show>
  )
}
