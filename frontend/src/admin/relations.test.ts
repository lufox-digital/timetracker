/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { describe, expect, it } from 'vitest'

import ontology from '../../../docs/ontology.md?raw'
import schema from '../../../sql/full.sql?raw'
import { adminEntities } from './entities'
import { ADMIN_PAGES, RELATIONS_KEY } from './pages'
import { type Concept, conceptLabel, conceptPage, CONCEPTS, DELETE_OUTCOMES, DELETE_RULES, type DeleteRule, PAGE_RELATIONS, SETUP_ORDER } from './relations'
import { MAP_NODES, mapEdges } from './relationsMap'

type Outcome = (typeof DELETE_OUTCOMES)[number]['key']

const OUTCOME_OF: Record<string, Outcome> = { RESTRICT: 'blockedBy', 'NO ACTION': 'blockedBy', CASCADE: 'removed', 'SET NULL': 'emptied' }

/** Every foreign key of the schema: `table.column` → referenced table and outcome of a delete there. */
function foreignKeys(sql: string): Map<string, { target: string; outcome: Outcome }> {
  const keys = new Map<string, { target: string; outcome: Outcome }>()
  let table = ''
  for (const line of sql.split('\n')) {
    table = line.match(/^\s*(?:CREATE|ALTER) TABLE `?(\w+)/)?.[1] ?? table
    const key = line.match(/FOREIGN KEY \(`?(\w+)`?\) REFERENCES `?(\w+)`?/)
    if (key !== null) {
      const action = line.match(/ON DELETE (CASCADE|SET NULL|RESTRICT|NO ACTION)/)?.[1] ?? 'RESTRICT'
      keys.set(`${table}.${key[1]}`, { target: key[2]!, outcome: OUTCOME_OF[action]! })
    }
  }

  return keys
}

const KEYS = foreignKeys(schema)
const RULES = [...DELETE_RULES].flatMap(([concept, rules]) =>
  DELETE_OUTCOMES.flatMap(({ key: outcome }) =>
    rules[outcome].flatMap((rule: DeleteRule) =>
      rule.columns.map((column) => ({ concept, table: rules.table, outcome, source: rule.source, column })))))

/** Whether the schema has the column at all. */
function columnExists(reference: string): boolean {
  const [table, column] = reference.split('.')
  const body = schema.split(new RegExp(`CREATE TABLE \`?${table}\`? \\(`))[1]?.split(/\n\)/)[0] ?? ''

  return new RegExp(`^\\s*\`?${column}\`? `, 'm').test(body)
}

describe('delete rules and the database schema', () => {
  it('reads every foreign key of sql/full.sql', () => {
    expect(KEYS.size).toBeGreaterThan(30)
    expect(KEYS.size).toBe(schema.match(/FOREIGN KEY/g)?.length)
  })

  it('names every foreign key that points to a described table', () => {
    const tables = new Set([...DELETE_RULES.values()].map((rules) => rules.table))
    const inSchema = [...KEYS].filter(([, key]) => tables.has(key.target)).map(([column, key]) => `${key.target} <- ${column}`)
    const described = RULES.filter((rule) => rule.source !== 'none' && KEYS.has(rule.column)).map((rule) => `${rule.table} <- ${rule.column}`)

    expect(described.toSorted()).toEqual(inSchema.toSorted())
  })

  it('gives a rule taken from a foreign key the outcome that key has', () => {
    const rules = RULES.filter((rule) => rule.source === 'fk')
    expect(rules.length).toBeGreaterThan(20)
    for (const rule of rules) {
      expect({ column: rule.column, outcome: rule.outcome }).toEqual({ column: rule.column, outcome: KEYS.get(rule.column)?.outcome })
    }
  })

  it('names every rule that differs from the schema', () => {
    // A new line here needs a reason in the code, not only in this list.
    expect(RULES.filter((rule) => rule.source === 'orm' || rule.source === 'app').map((rule) => `${rule.source} ${rule.outcome} ${rule.column}`)).toEqual([
      // User and Customer own the join tables, so deleting a team deletes its rows first.
      'orm removed teams_users.team_id',
      'orm removed teams_customers.team_id',
      // DeleteEntryAction deletes both halves of a pair and the Jira worklog.
      'app removed entries.paired_entry_id',
      'app removed entries.worklog_id',
    ])
  })

  it('claims "stays behind" only for a column that exists without a foreign key', () => {
    const rules = RULES.filter((rule) => rule.outcome === 'left')
    expect(rules.length).toBeGreaterThan(0)
    for (const rule of rules) {
      expect(rule.source).toBe('none')
      expect(columnExists(rule.column), rule.column).toBe(true)
      expect(KEYS.has(rule.column), rule.column).toBe(false)
    }
  })
})

describe('page relations', () => {
  it('describes every admin page, under its title', () => {
    const pages = [
      ...adminEntities().map((entity) => [entity.key, entity.title()]),
      ...[...ADMIN_PAGES].filter(([key]) => key !== RELATIONS_KEY).map(([key, page]) => [key, page.title()]),
    ]
    expect([...PAGE_RELATIONS].map(([key, page]) => [key, page.title()]).toSorted()).toEqual(pages.toSorted())
  })

  it('has delete rules for every master-data page', () => {
    for (const entity of adminEntities()) expect([...DELETE_RULES.keys()]).toContain(entity.key)
  })

  it('links concepts only to pages that exist', () => {
    for (const concept of Object.keys(CONCEPTS) as Concept[]) {
      const page = conceptPage(concept)
      if (page !== undefined) expect([...PAGE_RELATIONS.keys()]).toContain(page)
    }
  })

  it('orders the setup so that every step finds what it needs, apart from the first team', () => {
    expect([...SETUP_ORDER].toSorted()).toEqual(adminEntities().map((entity) => entity.key).toSorted())
    const missing = SETUP_ORDER.flatMap((concept, index) =>
      PAGE_RELATIONS.get(concept)!.needs.filter((need) => !SETUP_ORDER.slice(0, index).includes(need)).map((need) => `${concept} needs ${need}`))
    expect(missing).toEqual(['teams needs users'])
  })

  it('shows every master-data record and every need between them on the map', () => {
    expect([...MAP_NODES.keys()].toSorted()).toEqual([...adminEntities().map((entity) => entity.key), 'entries'].toSorted())
    expect(new Set([...MAP_NODES.values()].map(String)).size).toBe(MAP_NODES.size)
    const drawn = mapEdges().flatMap(({ from, to, both }) => [`${from}>${to}`, ...(both ? [`${to}>${from}`] : [])])
    for (const entity of adminEntities()) {
      for (const need of PAGE_RELATIONS.get(entity.key)!.needs) expect(drawn).toContain(`${entity.key}>${need}`)
    }
  })
})

describe('docs/ontology.md', () => {
  const cell = (concepts: readonly Concept[]): string => concepts.map(conceptLabel).join(', ') || '–'
  const table = (header: string[], rows: string[][]): string =>
    [header, header.map(() => '---'), ...rows].map((row) => `| ${row.join(' | ')} |`).join('\n').replaceAll('| ---', '|---').replaceAll('--- |', '---|')

  const TABLES: Record<string, string> = {
    pages: table(['Page', 'Needs', 'Affects', 'Good to know'], [...PAGE_RELATIONS.values()].map((page) =>
      [`**${page.title()}**`, cell(page.needs), cell(page.affects), page.note?.() ?? ''])),
    deletes: table(['Delete …', ...DELETE_OUTCOMES.map(({ label }) => label())], [...DELETE_RULES].map(([concept, rules]) =>
      [`**${conceptLabel(concept)}**`, ...DELETE_OUTCOMES.map(({ key }) => cell(rules[key].map((rule) => rule.concept)))])),
  }

  // After a change in relations.ts: bun run test src/admin/relations.test.ts -u
  it('holds the tables generated from relations.ts', async () => {
    let expected = ontology
    for (const [name, content] of Object.entries(TABLES)) {
      const block = new RegExp(`(<!-- generated:${name} [^\n]*-->\n)[\\s\\S]*?(\n<!-- /generated:${name} -->)`)
      expect(expected, `no block "${name}"`).toMatch(block)
      expected = expected.replace(block, (_all, start: string, end: string) => `${start}\n${content}\n${end}`)
    }
    await expect(expected).toMatchFileSnapshot('../../../docs/ontology.md')
  })
})
