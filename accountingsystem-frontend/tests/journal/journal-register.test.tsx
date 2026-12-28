import assert from 'node:assert/strict'
import test from 'node:test'

import { renderToStaticMarkup } from 'react-dom/server'

import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'
import { FinancialCommands, UnconfirmedWrite } from '@/features/(protected)/accounting/shared/financial-command'
import {
  fetchEntryForEdit,
  fetchJournalEntries,
  fetchJournalEntry,
  voidJournalEntry
} from '@/features/(protected)/accounting/transactions/journal-entries/api/journal-entries.api'
import {
  allowsManualActions,
  journalActions,
  getJournalColumns
} from '@/views/(protected)/accounting/transactions/journal-entries/components/JournalEntryColumns'
import JournalEntryLines, { journalTaxLabel } from '@/views/(protected)/accounting/transactions/journal-entries/components/JournalEntryLines'
import JournalEntryFilter from '@/views/(protected)/accounting/transactions/journal-entries/components/JournalEntryFilter'

const journalColumns = getJournalColumns(() => undefined)

const entry = {
  id: '815a744a-f36b-4920-a957-1a673947a2ca',
  sourceLinked: false,
  version: 'b'.repeat(64),
  date: '2026-01-31',
  prefix: 'JV',
  journalNumber: 10001,
  referenceNumber: 'Test',
  amount: 112,
  type: 'general',
  status: 'draft',
  fundSource: 'General',
  journalItems: [
    { type: 'debit' as const, accountName: 'Rent', accountCode: '5', amount: 100, isGeneratedInputVat: false },
    { type: 'debit' as const, accountName: 'Tax', accountCode: '2', amount: 12, isGeneratedInputVat: true },
    { type: 'credit' as const, accountName: 'Cash', accountCode: '1', amount: 112, isGeneratedInputVat: false }
  ]
}

test('journal actions follow role, source and status with an explicit void label', () => {
  const view = () => undefined
  const options = { view, edit: view, voidEntry: view }
  const labels = (row: typeof entry) => journalActions(row, options).map(item => item.label)
  const read = ['View journal JV-10001']

  assert.deepEqual(journalActions(entry, { view }).map(item => item.label), read)
  assert.deepEqual(labels(entry), [...read, 'Edit journal JV-10001', 'Void journal JV-10001'])
  assert.deepEqual(labels({ ...entry, status: 'posted' }), [...read, 'Void journal JV-10001'])
  assert.deepEqual(labels({ ...entry, status: 'void' }), read)
  assert.deepEqual(labels({ ...entry, sourceLinked: true }), read)
  assert.deepEqual(journalColumns.filter(column => column.numeric).map(column => column.sort), ['amount'])
  assert.deepEqual(journalColumns.flatMap(column => column.sort ?? []), [
    'date', 'journalNumber', 'referenceNumber', 'status', 'amount'
  ])
})

test('journal number opens a read-only review and the status radiogroup reflects the applied filter', () => {
  const column = journalColumns.find(column => column.sort === 'journalNumber')!
  const row = { ...entry, sourceLinked: true }
  const markup = renderToStaticMarkup(<>{column.render(row)}</>)
  const filters = renderToStaticMarkup(<JournalEntryFilter value='draft' setJournalStatus={() => undefined} />)

  assert.match(markup, /aria-label="View journal JV-10001, general"/)
  assert.match(markup, /Source linked/)
  assert.match(filters, /role="radiogroup" aria-label="Journal status"/)
  assert.match(filters, /type="radio"[^>]*checked=""[^>]*value="draft"/)
})

test('journal page validates metadata and every line and never edits a source transaction', async () => {
  const original = laravelBrowserClient.defaults.adapter
  const controller = new AbortController()
  const params = { search: '0', perPage: 10, currentPage: 21, sort: 'amount' as const, order: 'asc' }
  const meta = { current_page: 21, per_page: 10, total: 201 }
  let body: unknown = { data: [entry], meta }
  const read = () => fetchJournalEntries(params, 'harbor', controller.signal)

  try {
    laravelBrowserClient.defaults.adapter = async config => {
      if (config.url?.includes('?')) {
        assert.equal(config.url, '/api/v1/journal-entries?sort=amount&order=asc&search=0&per_page=10&page=21')
      }

      return { status: 200, config, headers: {}, statusText: 'OK', data: body }
    }

    assert.deepEqual((await read()).data, [entry])

    const disputed = { ...entry, date: null, dateReviewRequired: true }

    body = { data: [disputed], meta }
    const [row] = (await read()).data
    const view = () => undefined

    assert.deepEqual(journalActions(row, { view, edit: view, voidEntry: view }).map(action => action.label), [
      'View journal JV-10001'
    ])
    assert.match(renderToStaticMarkup(<>{journalColumns[0].render(row)}</>), /Unknown/)

    for (const invalid of [
      { data: [entry], meta: { ...meta, current_page: 20 } },
      { data: [entry], meta: { ...meta, total: 202 } },
      { data: [], meta },
      { data: [{ ...entry, version: undefined }], meta },
      { data: [{ ...entry, sourceLinked: null }], meta },
      { data: [{ ...entry, date: null }], meta },
      { data: [{ ...entry, dateReviewRequired: true }], meta },
      { data: [{ ...entry, date: '2026-02-30' }], meta },
      { data: [{ ...entry, journalItems: [{ amount: 'oops' }] }], meta }
    ]) {
      body = invalid
      await assert.rejects(read(), /Invalid journal register/)
    }

    body = { data: { ...entry, version: 'A'.repeat(64) } }
    await assert.rejects(fetchJournalEntry(entry.id, 'harbor'), /Invalid journal detail/)
    body = { ...entry, sourceLinked: true }
    await assert.rejects(fetchEntryForEdit(entry.id, 'harbor'), /source transaction/)
  } finally {
    laravelBrowserClient.defaults.adapter = original
  }
})

test('date review is a server filter and cannot silently include ordinary journals', async () => {
  const original = laravelBrowserClient.defaults.adapter
  const query = { status: 'posted', dateReview: true, perPage: 20, currentPage: 1 }
  const read = () => fetchJournalEntries(query, 'harbor', new AbortController().signal)
  let reviewed = true

  try {
    laravelBrowserClient.defaults.adapter = async config => {
      assert.equal(config.url, '/api/v1/journal-entries?status=posted&date_review=1&per_page=20&page=1')
      const row = { ...entry, status: 'posted', date: reviewed ? null : entry.date, dateReviewRequired: reviewed }
      const data = { data: [row], meta: { current_page: 1, per_page: 20, total: 1 } }

      return { status: 200, config, headers: {}, statusText: 'OK', data }
    }

    assert.equal((await read()).data[0].date, null)
    reviewed = false
    await assert.rejects(read(), /Invalid journal register/)
  } finally {
    laravelBrowserClient.defaults.adapter = original
  }
})

test('amount review preserves known amounts but hides uncertain totals and all manual actions', () => {
  const column = journalColumns.find(column => column.sort === 'amount')!
  const view = () => undefined
  const journalItems = entry.journalItems.map((item, index) => index === 1 ? { ...item, amount: null } : item)

  assert.equal(column.render({ ...entry, amount: 0 }), '0.00')
  assert.equal(column.render({ ...entry, amount: 999999999999.99 }), '999,999,999,999.99')

  for (const row of [
    { ...entry, amountReviewRequired: true, amount: null },
    { ...entry, amountReviewRequired: true, journalItems },
    { ...entry, amountReviewRequired: true, amount: null, journalItems }
  ]) {
    assert.equal(allowsManualActions(row), false)
    assert.deepEqual(journalActions(row, { view, edit: view, voidEntry: view }).map(action => action.label), [
      'View journal JV-10001'
    ])
    const cell = renderToStaticMarkup(<>{column.render(row)}</>)
    const html = renderToStaticMarkup(<JournalEntryLines entry={row} />)

    assert.match(cell, /Amount needs review/)
    assert.match(cell, row.amount === null ? /Unavailable/ : /112\.00/)
    assert.match(html, /role="alert".*Amount needs review/s)
    assert.match(html, row.amount === null ? /Stored journal amount: Unavailable/ : /Stored journal amount: 112\.00/)
    assert.match(html, /100\.00/)
    assert.match(html, /<tfoot\b.*Unavailable.*Unavailable.*<\/tfoot>/s)
    assert.doesNotMatch(html, /₱|>0\.00<|do not match|out of balance/)
    if (row.journalItems === journalItems) assert.match(html, /Generated input VAT.*Unavailable.*<\/tbody>/s)
  }
})

test('amount review validates both reads and intersects with date review on the server', async () => {
  const original = laravelBrowserClient.defaults.adapter
  const header = { ...entry, amount: null, amountReviewRequired: true }
  const line = { ...entry.journalItems[0], amount: null }
  const damaged = { ...entry, journalItems: [line], amountReviewRequired: true }
  const meta = { current_page: 1, per_page: 10, total: 1 }
  let row: unknown = entry
  let filters = ''

  const read = (amountReview = false, dateReview = false) =>
    fetchJournalEntries({ amountReview, dateReview }, 'harbor', new AbortController().signal)

  try {
    laravelBrowserClient.defaults.adapter = async config => {
      const list = config.url?.includes('?')

      if (list) assert.equal(config.url, `/api/v1/journal-entries?${filters}`)
      const data = list ? { data: [row], meta } : config.url?.endsWith('/edit') ? row : { data: row }

      return { status: 200, config, headers: {}, statusText: 'OK', data }
    }

    for (row of [
      { ...entry, amount: null },
      { ...damaged, amountReviewRequired: false },
      { ...entry, amountReviewRequired: true },
      { ...header, amountReviewRequired: 'true' },
      { ...entry, amount: -1 },
      { ...entry, amount: 0 },
      { ...entry, amount: 112.001 },
      { ...entry, amount: 1000000000000 },
      { ...entry, status: 'posted', amount: 112.01, amountReviewRequired: false },
      { ...entry, status: 'posted', journalItems: entry.journalItems.slice(0, 2) },
      { ...header, amount: '0' },
      { ...header, journalItems: [{ ...line, amount: -1 }] },
      { ...header, journalItems: [{ ...line, amount: undefined }] }
    ]) {
      await assert.rejects(read(), /Invalid journal register/)
      await assert.rejects(fetchJournalEntry(entry.id, 'harbor'), /Invalid journal detail/)
    }

    filters = 'amount_review=1'
    row = entry
    await assert.rejects(read(true), /Invalid journal register/)

    const imbalance = { ...entry, status: 'posted', amountReviewRequired: true, amount: 112.01 }

    for (row of [header, damaged, { ...damaged, amount: null }, imbalance, { ...imbalance, journalItems: [] }]) {
      assert.deepEqual((await read(true)).data, [row])
      assert.deepEqual(await fetchJournalEntry(entry.id, 'harbor'), row)
      await assert.rejects(fetchEntryForEdit(entry.id, 'harbor'), /Only an existing draft/)
    }

    filters = 'date_review=1&amount_review=1'
    await assert.rejects(read(true, true), /Invalid journal register/)
    row = { ...entry, date: null, dateReviewRequired: true }
    await assert.rejects(read(true, true), /Invalid journal register/)
    row = { ...header, date: null, dateReviewRequired: true }
    assert.deepEqual((await read(true, true)).data, [row])
  } finally {
    laravelBrowserClient.defaults.adapter = original
  }
})

test('retry identity includes reviewed contents even if journal number and amount stay the same', async () => {
  const original = laravelBrowserClient.defaults.adapter
  const sent: string[] = []
  const commands = new FinancialCommands()
  const scope = { companyId: 'harbor', actorId: 1, operation: 'journal.void' }

  async function attempt(version: string) {
    const target = { id: entry.id, version }

    await assert.rejects(commands.run(scope, target, request => voidJournalEntry(target, request)), UnconfirmedWrite)
  }

  try {
    laravelBrowserClient.defaults.adapter = async config => {
      sent.push(String(config.headers.get('Idempotency-Key')))
      throw new Error('Lost confirmation')
    }

    await attempt(entry.version)
    await attempt('c'.repeat(64))
    await attempt(entry.version)
    await attempt('')
    assert.equal(sent.length, 3)
    assert.notEqual(sent[0], sent[1])
    assert.equal(sent[0], sent[2])
  } finally {
    laravelBrowserClient.defaults.adapter = original
  }
})

test('stored lines use the persisted VAT amount and display disagreement instead of recalculating it', () => {
  const html = renderToStaticMarkup(<JournalEntryLines entry={entry} />)

  assert.match(html, /Generated input VAT/)
  assert.doesNotMatch(html, /do not match/)
  assert.equal(html.match(/112\.00/g)?.length, 4)
  assert.match(renderToStaticMarkup(<JournalEntryLines entry={{ ...entry, amount: 120 }} />), /do not match/)
})

test('journal tax labels preserve the stored rate once, including decimals and exempt lines', () => {
  assert.equal(journalTaxLabel('VAT 12%', 12), 'VAT 12%')
  assert.equal(journalTaxLabel('VAT (12.00 %)', 12), 'VAT (12.00 %)')
  assert.equal(journalTaxLabel('VAT', 12), 'VAT 12%')
  assert.equal(journalTaxLabel('VAT 12%', 2), 'VAT 12% 2%')
  assert.equal(journalTaxLabel(null, 0), '0%')
  assert.equal(journalTaxLabel('Exempt'), 'Exempt')
  assert.equal(journalTaxLabel(), '—')
})
