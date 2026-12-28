import assert from 'node:assert/strict'
import test from 'node:test'

import { AxiosError, type AxiosResponse } from 'axios'

import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'
import { ReportChangedError, reportRejection } from '../report-request'
import { downloadOverview, fetchLines, fetchOverview, money } from './api'

test('decimal text preserves the last cent beyond JavaScript integer precision', () => {
  assert.equal(money('-9007199254740993.01'), '-9,007,199,254,740,993.01')
  assert.equal(money('0.00'), '0.00')
})

test('overview, drill pages and exports share the submitted company, dates and validated snapshot', async () => {
  const original = laravelBrowserClient.defaults.adapter
  const version = 'a'.repeat(64)
  const dates = { date_from: '2026-02-01', date_to: '2026-02-28' }
  const draft = { ...dates, fileType: 'csv', search: 'local only' }

  const totals = {
    opening: '0.00',
    change: '0.00',
    closing: '0.00',
    operating: '0.00',
    other: '0.00',
    assets: '0.00',
    liabilities: '0.00',
    income: '0.00',
    expenses: '0.00',
    difference: '0.00'
  }

  const report = {
    companyId: 'one',
    incomplete: false,
    currency: 'Ledger units',
    issues: [],
    funds: [],
    unassigned: null,
    totals
  }

  let returned: string | undefined = version

  laravelBrowserClient.defaults.adapter = async config => {
    assert.equal(config.headers.get('X-Company-ID'), 'one')
    const lines = config.url?.endsWith('/lines')
    const csv = config.url?.endsWith('/download')

    if (lines || csv) assert.equal(config.headers.get('X-Report-Version'), version)
    assert.deepEqual(
      config.params,
      lines ? { ...dates, fund_id: 'a', account_id: 'b', scope: 'opening', page: 2 } : dates
    )

    return {
      status: 200,
      statusText: 'OK',
      config,
      headers: returned === undefined ? {} : { 'x-report-version': returned },
      data: csv ? new Blob(['Fund,Closing'], { type: 'text/csv' }) : lines ? { total: 0, data: [] } : report
    }
  }

  try {
    const snapshot = await fetchOverview('one', draft)
    const lines = () => fetchLines('one', draft, snapshot.version, 'a', 'b', 'opening', 2)
    const download = () => downloadOverview('one', draft, snapshot.version)

    await assert.rejects(fetchLines('one', draft, '', 'a', 'b', 'opening', 2), ReportChangedError)
    await assert.rejects(downloadOverview('one', draft, ' '), ReportChangedError)
    assert.equal((await lines()).total, 0)
    assert.equal((await download()).filename, 'fund-positions-2026-02-01-2026-02-28.csv')

    for (returned of ['b'.repeat(64), '', undefined]) {
      await assert.rejects(lines(), ReportChangedError)
      await assert.rejects(download(), ReportChangedError)
    }

    returned = version
    await assert.rejects(fetchOverview('', draft), /Select a company/)
    report.companyId = 'two'
    await assert.rejects(fetchOverview('one', draft), /Company changed/)
    report.companyId = 'one'
    totals.closing = ''
    await assert.rejects(fetchOverview('one', draft), /closing/)
  } finally {
    laravelBrowserClient.defaults.adapter = original
  }
})

test('version validation revokes drill-downs and files without treating invalid draft filters as stale', async t => {
  const original = laravelBrowserClient.defaults.adapter
  const dates = { date_from: '2026-02-01', date_to: '2026-02-28' }
  const version = 'a'.repeat(64)

  t.after(() => {
    laravelBrowserClient.defaults.adapter = original
  })

  laravelBrowserClient.defaults.adapter = async config => {
    const errors = config.url?.endsWith('/fund-overview')
      ? { date_from: ['Invalid date.'] }
      : { 'X-Report-Version': ['Generate the report first.'] }

    config.headers.delete('X-Report-Version')
    const data = config.responseType === 'blob' ? new Blob([JSON.stringify({ errors })]) : { errors }

    throw new AxiosError('Invalid request', undefined, config, undefined, { status: 422, data } as AxiosResponse)
  }

  const revoked = (error: unknown) => reportRejection(error) === 'changed'

  await assert.rejects(fetchLines('one', dates, version, 'a', 'b', 'opening', 2), revoked)
  await assert.rejects(downloadOverview('one', dates, version), revoked)
  await assert.rejects(fetchOverview('one', dates), error => reportRejection(error) === undefined)
})
