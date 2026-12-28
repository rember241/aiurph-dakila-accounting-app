import assert from 'node:assert/strict'
import test from 'node:test'

import { isCancel } from 'axios'

import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'
import { fetchGeneralLedgerAccounts } from '../books/general-ledger/api/general-ledger.api'
import { fetchCashFlow } from './cash-flow/api/cash-flow.api'
import { fetchBalanceSheet, downloadBalanceSheet } from './balance-sheet/api/balance-sheet.api'
import { generateIncomeStatement, downloadIncomeStatement } from './income-statement/api/income-statement.api'
import { fetchTrialBalance, downloadTrialBalance } from './trial-balance/api/trial-balance.api'
import { downloadFundActivity, fetchFundSourceActivity } from '../setup/fund-sources/api/fund-sources.api'
import { formatReportMoney } from './report-money'
import { reportCurrency, unconfirmedCurrency } from './report-version'

test('only a complete, consistent PHP declaration establishes the report currency', () => {
  const status = { 'x-report-currency-status': 'confirmed' }
  const code = { 'x-report-currency-code': 'PHP' }

  assert.deepEqual(reportCurrency({ ...status, ...code }), { currencyCode: 'PHP', currencyReview: undefined })

  for (const headers of [{}, status, code, { ...status, 'x-report-currency-code': 'USD' },
    { ...status, ...code, 'x-report-currency-review': 'Review' }, { ...code, 'x-report-currency-status': 'unconfirmed' }]) {
    assert.deepEqual(reportCurrency(headers), { currencyCode: null, currencyReview: unconfirmedCurrency })
  }
})

test('fund activity keeps the final cent and verifies the account export across drill-down pages', async t => {
  const original = laravelBrowserClient.defaults.adapter
  const version = 'b'.repeat(64)
  const query = { dateFrom: '2026-04-01', dateTo: '2026-04-30', lineAccountId: 'cash', page: 2, perPage: 5 }
  const warning = 'PHP amounts shown without conversion.'
  const amount = '100000000000000.01'

  const snapshot = {
    fundSource: { id: 'fund', name: 'Grant', status: 'active', archived: false },
    period: { from: query.dateFrom, to: query.dateTo },
    basis: 'posted_journal_activity',
    notice: 'Posted activity',
    accounts: [
      { id: 'cash', code: '1000', name: 'Cash', debit: amount, credit: '0.00' },
      { id: 'sales', code: '4100', name: 'Sales', debit: '0.00', credit: amount }
    ],
    totals: { debit: amount, credit: amount, netActivity: 0, entryCount: 101, lineCount: 202 },
    unassigned: { debit: 0, credit: 0, netActivity: 0, entryCount: 0 },
    lines: { data: [], meta: { total: 0, per_page: 5, current_page: 2, last_page: 1 } }
  }

  let returned: string | undefined = version

  t.after(() => { laravelBrowserClient.defaults.adapter = original })

  laravelBrowserClient.defaults.adapter = async config => {
    const file = config.responseType === 'blob'

    assert.equal(config.headers.get('X-Company-ID'), 'company')

    if (file) {
      assert.equal(config.headers.get('X-Report-Version'), version)
      assert.deepEqual(config.params, { date_from: query.dateFrom, date_to: query.dateTo })
    }

    return {
      status: 200, statusText: 'OK', config,
      headers: { 'x-report-version': returned, 'x-report-currency-review': warning },
      data: file ? new Blob([amount], { type: 'text/csv' }) : snapshot
    }
  }

  const load = () => fetchFundSourceActivity('fund', query, 'company')
  const data = await load()
  const download = () => downloadFundActivity('fund', query.dateFrom, query.dateTo, 'company', data.version)

  assert.equal(data.version, version)
  assert.equal(data.currencyReview, warning)
  assert.match(formatReportMoney(data.totals.debit), /100,000,000,000,000\.01$/)
  assert.equal(await (await download()).text(), amount)
  returned = 'c'.repeat(64)
  await assert.rejects(download(), /Unexpected report version/)
  returned = undefined
  await assert.rejects(load(), /Invalid report snapshot/)
  returned = version
  snapshot.fundSource.id = 'other'
  await assert.rejects(load(), /Invalid fund activity/)
  snapshot.fundSource.id = 'fund'
  snapshot.accounts[1].credit = '100000000000000.02'
  await assert.rejects(load(), /Invalid fund activity/)
})

test('all five reports forward company and signal; downloads also verify submitted filters and version', async () => {
  const original = laravelBrowserClient.defaults.adapter
  const version = 'a'.repeat(64)
  const review = 'Company-wide currency review through 2026-02-28.'
  let returned: string | undefined = version
  const generated = new Map<string, string>()
  const context = { companyId: 'company-a', signal: new AbortController().signal }

  laravelBrowserClient.defaults.adapter = async config => {
    assert.equal(config.headers.get('X-Company-ID'), context.companyId)
    assert.equal(config.signal, context.signal)
    const url = new URL(config.url!, 'https://example.test')
    const download = url.pathname.endsWith('/download')

    if (download) {
      assert.equal(config.headers.get('X-Report-Version'), version)
      assert.equal(config.responseType, 'blob')
      url.searchParams.delete('fileType')
      assert.equal(url.search, generated.get(url.pathname.replace('/download', '')))
    } else {
      generated.set(url.pathname, url.search)
    }

    return {
      status: 200,
      statusText: 'OK',
      headers: { 'x-report-version': returned, 'x-report-currency-review': download ? undefined : review },
      data: download ? new Blob(['report']) : [],
      config
    }
  }

  try {
    const date = { date: '2026-02-28' }
    const common = { accountIds: ['a', 'b', 'c'], compareWith: 'specific' as const, numberOfPeriods: 1 }
    const balance = { ...common, ...date, compareDate: '2025-12-31' }

    const income = {
      ...common,
      startDate: '2026-02-01',
      endDate: date.date,
      compareStartDate: '2025-02-01',
      compareEndDate: '2025-02-28'
    }

    const cash = await fetchCashFlow(income, context)
    const ledger = await fetchGeneralLedgerAccounts(income, context)
    const first = await fetchBalanceSheet(balance, context)
    const second = await generateIncomeStatement(income, context)
    const third = await fetchTrialBalance(date, context)

    for (const snapshot of [cash, ledger, first, second, third]) assert.equal(snapshot.currencyReview, review)

    await downloadBalanceSheet({ ...balance, fileType: 'csv' }, first.version, context)
    await downloadIncomeStatement({ ...income, fileType: 'xlsx' }, second.version, context)
    await downloadTrialBalance({ ...date, fileType: 'pdf' }, third.version, context)
    returned = 'b'.repeat(64)
    await assert.rejects(
      downloadTrialBalance({ ...date, fileType: 'pdf' }, third.version, context),
      /Unexpected report version/
    )
    returned = undefined
    await assert.rejects(fetchTrialBalance(date, context), /Invalid report snapshot/)
  } finally {
    laravelBrowserClient.defaults.adapter = original
  }
})

test('a withdrawn download rejects even when its matching file arrives late', async () => {
  const original = laravelBrowserClient.defaults.adapter
  const version = 'a'.repeat(64)
  const controller = new AbortController()
  const started = Promise.withResolvers<void>()
  const release = Promise.withResolvers<void>()

  laravelBrowserClient.defaults.adapter = async config => {
    started.resolve()
    await release.promise

    return {
      config,
      status: 200,
      statusText: 'OK',
      data: new Blob(['report']),
      headers: { 'x-report-version': version }
    }
  }

  try {
    const query = { date: '2026-02-28', fileType: 'pdf' as const }
    const context = { companyId: 'company-a', signal: controller.signal }
    const pending = downloadTrialBalance(query, version, context)

    await started.promise
    controller.abort()
    release.resolve()
    await assert.rejects(pending, isCancel)
    await assert.rejects(fetchTrialBalance(query, { ...context, companyId: '' }), /Select a company/)
  } finally {
    laravelBrowserClient.defaults.adapter = original
  }
})
