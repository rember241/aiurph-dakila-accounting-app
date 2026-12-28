import assert from 'node:assert/strict'
import test from 'node:test'

import { renderToStaticMarkup } from 'react-dom/server'

import {
  formatReportMoney,
  formatVariancePercent,
  isReportAmount,
  reportTotals
} from '../../src/features/(protected)/accounting/reports/report-money'
import TableView from '../../src/views/(protected)/accounting/books/general-ledger/componenets/TableView'

const first = '100000000000000.01'
const second = '100000000000000.02'

test('report amounts accept legacy numbers and canonical decimal strings, not unsafe numeric payloads', () => {
  for (const value of [0, -3.25, 9999999999999.99, first, `-${second}`, '0.00']) assert.ok(isReportAmount(value))

  for (const value of [null, Infinity, NaN, 1e13, -1e13, '1e13', '01.00', '1.2', '1.234', '']) {
    assert.equal(isReportAmount(value), false)
  }
})

test('ledger units preserve adjacent cents, signs and ordinary values without assuming a currency', () => {
  assert.equal(formatReportMoney(first), '100,000,000,000,000.01')
  assert.equal(formatReportMoney(second), '100,000,000,000,000.02')
  assert.equal(formatReportMoney(`-${first}`), '(100,000,000,000,000.01)')
  assert.equal(formatReportMoney(-0.01), '(0.01)')
  assert.equal(formatReportMoney('-0.00'), '0.00')
  assert.equal(formatReportMoney(null), '—')
  assert.equal(formatReportMoney(1234.5), '1,234.50')
})

test('mixed totals and comparisons retain a one-cent imbalance beyond default decimal precision', () => {
  const totals = reportTotals([
    { debit: first, credit: second },
    { debit: second, credit: second },
    { debit: 0.1, credit: '0.10' }
  ])

  assert.equal(totals.debit.toFixed(2), '200000000000000.13')
  assert.equal(totals.credit.minus(totals.debit).toFixed(2), '0.01')
  assert.equal(totals.credit.cmp(totals.debit), 1)
  assert.ok(totals.debit.plus('999999999999999999999.99').minus('999999999999999999999.99').eq(totals.debit))
  assert.equal(formatVariancePercent(second, '0.01'), '1000000000000000100.00%')
  assert.equal(formatVariancePercent(-75, -100), '25.00%')
  assert.equal(formatVariancePercent(first, '0.00'), '—')
})

test('ledger renders opening, history, zero dash and computed ending without losing a cent', () => {
  const transactionData = [
    { id: '1', date: '2026-01-01', journalNumber: 'J1', description: 'Sale', debit: 0.01, credit: '0.00', balance: second }
  ]

  const html = renderToStaticMarkup(
    <TableView
      totals={reportTotals(transactionData)}
      normalBalance='debit'
      openingBalance={first}
      transactionData={transactionData}
    />
  )

  assert.ok(!html.includes('₱'))
  assert.ok(html.includes('100,000,000,000,000.01'))
  assert.equal(html.split('100,000,000,000,000.02').length - 1, 2)
  assert.equal(html.split('>0.00<').length - 1, 1)
})
