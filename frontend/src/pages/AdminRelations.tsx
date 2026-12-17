/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { A } from '@solidjs/router'
import { createUniqueId, For, Show } from 'solid-js'

import { ENTRY_AFFECTS, ENTRY_NEEDS, MAP_NODES, mapEdges } from '../admin/relationsMap'
import { type Concept, conceptLabel, conceptPage, DELETE_OUTCOMES, DELETE_RULES, PAGE_RELATIONS, SETUP_ORDER } from '../admin/relations'
import { m } from '../paraglide/messages.js'

const DOCS_URL = 'https://github.com/lufox-digital/timetracker/blob/main/docs/ontology.md'

const BOX = { width: 188, height: 44, stepX: 250, stepY: 92, pad: 6 }
const centre = ([column, row]: readonly [number, number]): [number, number] => [
  BOX.pad + BOX.width / 2 + column * BOX.stepX,
  BOX.pad + BOX.height / 2 + row * BOX.stepY,
]

/** The point where the line from `from` to `to` leaves the box around `from`. */
function boxEdge(from: [number, number], to: [number, number]): [number, number] {
  const dx = to[0] - from[0]
  const dy = to[1] - from[1]
  const gap = 5
  const scale = Math.min(
    dx === 0 ? Infinity : (BOX.width / 2 + gap) / Math.abs(dx),
    dy === 0 ? Infinity : (BOX.height / 2 + gap) / Math.abs(dy),
  )

  return [from[0] + dx * scale, from[1] + dy * scale]
}

/** A picture of the "needs" relations. The table below says the same in text. */
function RelationsMap() {
  const arrow = createUniqueId()
  const width = BOX.pad * 2 + BOX.width + 3 * BOX.stepX
  const height = BOX.pad * 2 + BOX.height + 3 * BOX.stepY

  return (
    <div class="relations-scroll" role="region" aria-label={m.relations_map_heading()} tabindex="0">
      <svg class="relations-map" viewBox={`0 0 ${width} ${height}`} role="img" aria-label={m.relations_map_caption()}>
        <defs>
          <marker id={arrow} viewBox="0 0 10 10" refX="9" refY="5" markerWidth="8" markerHeight="8" orient="auto-start-reverse">
            <path d="M0 0 10 5 0 10z" />
          </marker>
        </defs>
        <For each={mapEdges()}>
          {(edge) => {
            const from = centre(MAP_NODES.get(edge.from)!)
            const to = centre(MAP_NODES.get(edge.to)!)
            const [x1, y1] = boxEdge(from, to)
            const [x2, y2] = boxEdge(to, from)

            return <line x1={x1} y1={y1} x2={x2} y2={y2} marker-end={`url(#${arrow})`} marker-start={edge.both ? `url(#${arrow})` : undefined} />
          }}
        </For>
        <For each={[...MAP_NODES]}>
          {([concept, position]) => {
            const [x, y] = centre(position)

            return (
              <g class={concept === 'entries' ? 'relations-node is-core' : 'relations-node'}>
                <rect x={x - BOX.width / 2} y={y - BOX.height / 2} width={BOX.width} height={BOX.height} rx="9" />
                <text x={x} y={y}>{conceptLabel(concept)}</text>
              </g>
            )
          }}
        </For>
      </svg>
    </div>
  )
}

/** Concepts as a list; one that has an admin page links to it. */
function ConceptList(props: Readonly<{ concepts: readonly Concept[] }>) {
  return (
    <Show when={props.concepts.length > 0} fallback={<span class="relations-nothing">{m.relations_nothing()}</span>}>
      <ul class="relations-concepts">
        <For each={props.concepts}>
          {(concept) => (
            <li>
              <Show when={conceptPage(concept)} fallback={conceptLabel(concept)}>
                {(page) => <A href={`/admin/${page()}`}>{conceptLabel(concept)}</A>}
              </Show>
            </li>
          )}
        </For>
      </ul>
    </Show>
  )
}

/** Administration → Relationships: which records need each other, what a change
 *  affects and what a delete does. Everything comes from admin/relations.ts. */
export default function AdminRelations() {
  const pagesHeading = createUniqueId()
  const deleteHeading = createUniqueId()

  return (
    <div class="relations-page">
      <p class="help-lead">
        {m.relations_intro()}{' '}
        <a href={DOCS_URL} target="_blank" rel="noopener noreferrer">{m.relations_docs_link()}</a>
      </p>

      <section class="help-section">
        <h2>{m.relations_map_heading()}</h2>
        <p>{m.relations_map_caption()}</p>
        <RelationsMap />
      </section>

      <section class="help-section">
        <h2>{m.relations_order_heading()}</h2>
        <p>{m.relations_order_intro()}</p>
        <ol class="relations-order">
          <For each={SETUP_ORDER}>
            {(concept) => <li><A href={`/admin/${conceptPage(concept)}`}>{conceptLabel(concept)}</A></li>}
          </For>
        </ol>
      </section>

      <section class="help-section">
        <h2 id={pagesHeading}>{m.relations_pages_heading()}</h2>
        <div class="relations-scroll" role="region" aria-labelledby={pagesHeading} tabindex="0">
          <table class="relations-table">
            <thead>
              <tr>
                <th scope="col">{m.relations_col_page()}</th>
                <th scope="col">{m.relations_needs()}</th>
                <th scope="col">{m.relations_affects()}</th>
                <th scope="col">{m.relations_note()}</th>
              </tr>
            </thead>
            <tbody>
              <For each={[...PAGE_RELATIONS].filter(([, page]) => page.needs.length + page.affects.length > 0)}>
                {([key, page]) => (
                  <tr>
                    <th scope="row"><A href={`/admin/${key}`}>{page.title()}</A></th>
                    <td><ConceptList concepts={page.needs} /></td>
                    <td><ConceptList concepts={page.affects} /></td>
                    <td>{page.note?.()}</td>
                  </tr>
                )}
              </For>
              {/* Has no administration page, but is on the map. */}
              <tr>
                <th scope="row">{conceptLabel('entries')}</th>
                <td><ConceptList concepts={ENTRY_NEEDS} /></td>
                <td><ConceptList concepts={ENTRY_AFFECTS} /></td>
                <td />
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <section class="help-section">
        <h2 id={deleteHeading}>{m.relations_delete_heading()}</h2>
        <p>{m.relations_delete_intro()}</p>
        <div class="relations-scroll" role="region" aria-labelledby={deleteHeading} tabindex="0">
          <table class="relations-table">
            <thead>
              <tr>
                <th scope="col">{m.relations_col_record()}</th>
                <For each={DELETE_OUTCOMES}>{(outcome) => <th scope="col">{outcome.label()}</th>}</For>
              </tr>
            </thead>
            <tbody>
              <For each={[...DELETE_RULES].filter(([, rules]) => DELETE_OUTCOMES.some(({ key }) => rules[key].length > 0))}>
                {([concept, rules]) => (
                  <tr>
                    <th scope="row">{conceptLabel(concept)}</th>
                    <For each={DELETE_OUTCOMES}>
                      {({ key }) => <td><ConceptList concepts={rules[key].map((rule) => rule.concept)} /></td>}
                    </For>
                  </tr>
                )}
              </For>
            </tbody>
          </table>
        </div>
      </section>
    </div>
  )
}
