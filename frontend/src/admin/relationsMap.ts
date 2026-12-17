/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { type Concept, PAGE_RELATIONS } from './relations'

/** Column and row of every record on the map. Every arrow keeps clear of the
 *  boxes it does not belong to; check the picture after moving one. */
export const MAP_NODES = new Map<Concept, readonly [number, number]>([
  ['teams', [1, 0]], ['customers', [2, 0]], ['ticketsystems', [3, 0]],
  ['users', [0, 1]], ['projects', [2, 1]], ['personio', [3, 1]],
  ['contracts', [0, 2]], ['entries', [1, 2]], ['presets', [3, 2]],
  ['holidays', [0, 3]], ['activities', [1, 3]],
])

/** What a time entry needs: the four records it is booked on. */
export const ENTRY_NEEDS: Concept[] = ['users', 'customers', 'projects', 'activities']

/** Where a time entry is copied to. */
export const ENTRY_AFFECTS: Concept[] = ['jiraWorklogs', 'personioSync']

export interface MapEdge { from: Concept; to: Concept; both: boolean }

/** One arrow per "needs" relation between two records on the map; a mutual need
 *  is one arrow with two heads. */
export function mapEdges(): MapEdge[] {
  const needs = (concept: Concept): Concept[] => (concept === 'entries' ? ENTRY_NEEDS : PAGE_RELATIONS.get(concept)?.needs ?? [])
  const edges: MapEdge[] = []
  for (const from of MAP_NODES.keys()) {
    for (const to of needs(from)) {
      const reverse = edges.find((edge) => edge.from === to && edge.to === from)
      if (reverse !== undefined) {
        reverse.both = true
      } else {
        edges.push({ from, to, both: false })
      }
    }
  }

  return edges
}
