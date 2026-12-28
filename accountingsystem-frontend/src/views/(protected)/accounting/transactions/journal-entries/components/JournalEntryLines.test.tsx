import assert from 'node:assert/strict'
import test from 'node:test'

import { renderToStaticMarkup } from 'react-dom/server'

import { journalRow } from '@/features/(protected)/accounting/transactions/journal-entries/model/journal-entries.schema'
import type { JournalItem } from '@/features/(protected)/accounting/transactions/journal-entries/model/journal-entries.types'
import JournalEntryLines from './JournalEntryLines'

const expense: JournalItem = { accountCode: '510', accountName: 'Supplies', type: 'debit', amount: 100 }
const vat: JournalItem = { accountCode: '120', accountName: 'Input VAT', type: 'debit', amount: 12 }
const payable: JournalItem = { accountCode: '210', accountName: 'Payable', type: 'credit', amount: 112 }

function render(amount: number, journalItems: JournalItem[]) {
  const html = renderToStaticMarkup(<JournalEntryLines entry={{ amount, journalItems }} />)
  const footer = html.match(/<tfoot\b[^>]*>(.*?)<\/tfoot>/s)?.[1]

  assert.ok(footer)
  assert.match(html, /aria-label="Journal lines"/)

  assert.match(html, /Amounts are in ledger units. Currency is unverified/)
  assert.doesNotMatch(html, /₱/)

  const totals = Array.from(footer.matchAll(/>([\d,]+\.\d{2})<\/td>/g), match => match[1])

  return { html, totals }
}

test('the generated VAT debit is counted once alongside the taxed base', () => {
  const { html, totals } = render(112, [
    { ...expense, taxName: 'VAT', taxRate: 12 },
    { ...vat, isGeneratedInputVat: true },
    payable
  ])

  assert.deepEqual(totals, ['112.00', '112.00'])
  assert.match(html, /Generated input VAT/)
  assert.match(html, /VAT 12%/)
  assert.equal(html.match(/\b12\.00/g)?.length, 1)
  assert.doesNotMatch(html, /124\.00|role="alert"/)
})

test('legacy VAT with unknown origin is neither manual nor generated and counts once', () => {
  const row = journalRow.parse({
    id: '807c476e-8d2b-44ad-b308-552685363554', version: 'a'.repeat(64), sourceLinked: true,
    prefix: 'JV', journalNumber: 1, date: '2026-12-01', type: 'general', status: 'posted',
    fundSource: 'General', referenceNumber: 'A', amount: 112,
    journalItems: [
      { ...expense, isGeneratedInputVat: false },
      { ...vat, isGeneratedInputVat: null },
      { ...payable, isGeneratedInputVat: false }
    ]
  })

  const { html, totals } = render(112, row.journalItems)

  assert.deepEqual(totals, ['112.00', '112.00'])
  assert.equal(html.match(/Line origin unknown/g)?.length, 1)
  assert.doesNotMatch(html, /manual|generated input VAT/i)
})

test('manual VAT and repeated account lines remain distinct, with exact decimal totals', () => {
  const { html, totals } = render(0.33, [
    { ...expense, amount: 0.1, description: 'First purchase' },
    { ...expense, amount: 0.2, description: 'Second purchase' },
    { ...vat, amount: 0.03, description: 'Manual VAT' },
    { ...payable, amount: 0.33 }
  ])

  assert.deepEqual(totals, ['0.33', '0.33'])
  assert.equal(html.match(/510 · Supplies/g)?.length, 2)
  assert.match(html, /First purchase.*Second purchase.*Manual VAT/s)
  assert.doesNotMatch(html, /Generated input VAT|role="alert"/)
})

test('Sales tax-only credit metadata does not add tax on tax', () => {
  const { html, totals } = render(112, [
    { accountCode: '110', accountName: 'Receivable', type: 'debit', amount: 112 },
    { accountCode: '410', accountName: 'Sales', type: 'credit', amount: 100 },
    { accountCode: '220', accountName: 'Output VAT', type: 'credit', amount: 12, taxName: 'VAT', taxRate: 12 }
  ])

  assert.deepEqual(totals, ['112.00', '112.00'])
  assert.match(html, /Output VAT/)
  assert.doesNotMatch(html, /\b1\.44|113\.44|role="alert"/)
})

test('out-of-balance lines and equal totals against a wrong header are both flagged without adjusting amounts', () => {
  const missing = render(112, [expense, payable])
  const wrongHeader = render(100, [expense, vat, payable])

  assert.deepEqual(missing.totals, ['100.00', '112.00'])
  assert.match(missing.html, /role="alert".*out of balance/s)
  assert.deepEqual(wrongHeader.totals, ['112.00', '112.00'])
  assert.match(wrongHeader.html, /role="alert".*do not match the stored journal amount/s)
  assert.doesNotMatch(wrongHeader.html, /out of balance/)
})
