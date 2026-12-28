import assert from 'node:assert/strict'
import test from 'node:test'

import Decimal from 'decimal.js'

import { fetchGeneralLedgerAccounts } from '../../src/features/(protected)/accounting/books/general-ledger/api/general-ledger.api'
import {
  fetchBalanceSheet,
  downloadBalanceSheet
} from '../../src/features/(protected)/accounting/reports/balance-sheet/api/balance-sheet.api'
import { balanceCheck } from '../../src/features/(protected)/accounting/reports/balance-sheet/model/balance-check'
import { fetchCashFlow } from '../../src/features/(protected)/accounting/reports/cash-flow/api/cash-flow.api'
import { formatReportMoney } from '../../src/features/(protected)/accounting/reports/report-money'
import {
  generateIncomeStatement,
  downloadIncomeStatement
} from '../../src/features/(protected)/accounting/reports/income-statement/api/income-statement.api'
import {
  checkedDownload,
  reportConfig,
  ReportChangedError
} from '../../src/features/(protected)/accounting/reports/report-request'
import {
  fetchTrialBalance,
  downloadTrialBalance
} from '../../src/features/(protected)/accounting/reports/trial-balance/api/trial-balance.api'
import { laravelBrowserClient } from '../../src/lib/axios/auth/laravel-browser-client'
import { formatDecimal } from '../../src/utils/currencyFormatter'

const companyId = '10000000-0000-4000-8000-000000000001'
const version = 'a'.repeat(64)

const filters = {
  date: '2026-12-31',
  startDate: '2026-12-01',
  endDate: '2026-12-31',
  compareWith: 'period' as const,
  numberOfPeriods: 1,
  compareDate: '',
  compareStartDate: '',
  compareEndDate: '',
  accountIds: ['sales']
}

test('every report request binds the session to the displayed company, including export and recheck', async () => {
  const original = laravelBrowserClient.defaults.adapter
  const context = { companyId, signal: new AbortController().signal }
  const csv = { ...filters, fileType: 'csv' as const }
  const urls: string[] = []

  laravelBrowserClient.defaults.adapter = async config => {
    assert.equal(config.headers.get('X-Company-ID'), companyId)
    urls.push(config.url!.split('?')[0])
    assert.equal(config.signal, context.signal)
    const file = config.responseType === 'blob'

    if (file) {
      assert.equal(config.headers.get('Accept'), 'text/csv')
      assert.equal(config.headers.get('X-Report-Version'), version)
    }

    return {
      config, status: 200, statusText: 'OK', headers: { 'x-report-version': version },
      data: file ? new Blob(['report'], { type: 'text/csv' }) : []
    }
  }

  try {
    assert.throws(() => reportConfig({ companyId: ' ' }), /Select a company/)
    await assert.rejects(downloadBalanceSheet(csv, ' ', context), ReportChangedError)
    await assert.rejects(downloadIncomeStatement(csv, '', context), ReportChangedError)
    await assert.rejects(downloadTrialBalance(csv, 'invalid', context), ReportChangedError)
    assert.equal(urls.length, 0)
    await fetchGeneralLedgerAccounts(filters, context)
    await fetchCashFlow(filters, context)
    const balance = await fetchBalanceSheet(filters, context)

    await downloadBalanceSheet(csv, balance.version, context)
    const income = await generateIncomeStatement(filters, context)

    await downloadIncomeStatement(csv, income.version, context)
    const trial = await fetchTrialBalance(filters, context)

    await checkedDownload(
      filters,
      trial,
      () => downloadTrialBalance(csv, trial.version, context),
      applied => fetchTrialBalance(applied, context)
    )
    assert.equal(urls.length, 9)
    assert.equal(urls.filter(url => url.endsWith('/download')).length, 3)
  } finally {
    laravelBrowserClient.defaults.adapter = original
  }
})

test('a one-cent change in a comparison period blocks release even when Number would round it away', async () => {
  const original = laravelBrowserClient.defaults.adapter
  const before = '80000000000000.01'
  const after = '80000000000000.02'
  let comparison = before

  laravelBrowserClient.defaults.adapter = async config => ({
    config,
    status: 200,
    statusText: 'OK',
    headers: { 'x-report-version': version },
    data: { totalRevenue: ['25000.00', comparison], accounts: [{ previousBalances: [comparison] }] }
  })

  try {
    assert.equal(Number(before), Number(after))
    const load = () => generateIncomeStatement(filters, { companyId, signal: new AbortController().signal })
    const preview = await load()

    assert.match(formatReportMoney(preview.data.totalRevenue[1]), /80,000,000,000,000\.01/)
    assert.match(formatDecimal(new Decimal(before).plus('0.01')), /80,000,000,000,000\.02/)
    comparison = after
    await assert.rejects(
      checkedDownload(filters, preview, async () => 'csv', load),
      ReportChangedError
    )
  } finally {
    laravelBrowserClient.defaults.adapter = original
  }
})

test('balance sheet names all unbalanced columns, including a cent in a comparison or variance', () => {
  const labels = ['Current', 'Previous', 'Variance']
  const totalAssets = ['125000.00', '80000000000000.02', '-79999999875000.02'] as const

  const check = (totalLiabilitiesEquities: `${number}`[]) =>
    balanceCheck({ labels, totalAssets: [...totalAssets], totalLiabilitiesEquities })

  assert.equal(check([...totalAssets]).label, 'Totals balance')
  assert.equal(check(['125000.00']).label, 'Review required')
  const result = check(['125000.00', '80000000000000.01', '-79999999875000.01'])

  assert.equal(result.label, 'Out of balance')
  assert.doesNotMatch(result.message, /Current/)
  assert.ok(
    result.message.includes(
      'Previous: 0.01; Variance: (0.01)'
    )
  )
})

test('balance sheet checks comparison rows to the cent even when the totals match', async () => {
  const original = laravelBrowserClient.defaults.adapter
  const before = '80000000000000.01'
  const after = '80000000000000.02'
  let moved = false

  laravelBrowserClient.defaults.adapter = async config => ({
    config,
    status: 200,
    statusText: 'OK',
    headers: { 'x-report-version': version },
    data: {
      totalAssets: ['125000.00', '160000000000000.03'],
      accounts: [
        { id: 'cash', previousBalances: [moved ? after : before] },
        { id: 'receivables', previousBalances: [moved ? before : after] }
      ]
    }
  })

  try {
    const load = () => fetchBalanceSheet(filters, { companyId, signal: new AbortController().signal })
    const preview = await load()

    assert.equal(preview.data.accounts[0].previousBalances?.[0], before)
    assert.equal(preview.data.totalAssets[1], '160000000000000.03')
    moved = true
    await assert.rejects(
      checkedDownload(filters, preview, async () => 'csv', load),
      ReportChangedError
    )
  } finally {
    laravelBrowserClient.defaults.adapter = original
  }
})
