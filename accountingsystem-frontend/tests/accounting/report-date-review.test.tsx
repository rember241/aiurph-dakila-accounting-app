import assert from 'node:assert/strict'
import test from 'node:test'

import { useState } from 'react'

import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { renderToStaticMarkup } from 'react-dom/server'

import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'
import {
  isReportDateReview,
  rejectReportDownload,
  reportAmountGuidance,
  reportDateGuidance,
  reportReviewGuidance,
  retryLedgerRead
} from '@/features/(protected)/accounting/reports/report-date-review'
import { useSubmittedReport } from '@/features/(protected)/accounting/reports/useSubmittedReport'
import { ledgerScope, reportAccessGuidance, retryAuthorizedRead, useLedgerReview } from '@/features/(protected)/accounting/reports/useReportAccess'
import { fundLineLabels, FundOfflineNotice } from '@/views/(protected)/accounting/setup/fund-sources/components/FundSourceActivityDrawer'
import { downloadFundActivity } from '@/features/(protected)/accounting/setup/fund-sources/api/fund-sources.api'
import { useFundSourceActivityQuery } from '@/features/(protected)/accounting/setup/fund-sources/api/fund-sources.queries'
import { ReportNotice } from '@/views/(protected)/accounting/reports/ReportScope'
import CurrentTenantAccessProvider from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { createEmptyCurrentTenantAccessState } from '@/features/auth/access/model/access.schema'
import { useAccountingOverview } from '@/views/(protected)/dashboard/hooks/useAccountingOverview'

const payload = { code: 'financial_report_date_review', message: 'A posted journal has an invalid date.' }
const conflict = (data: unknown, status = 409) => ({ isAxiosError: true, response: { status, data, headers: {} } })
const amount = { code: 'financial_report_amount_review' }
const asBlob = (data: unknown) => new Blob([JSON.stringify(data)], { type: 'application/json' })
const blob = asBlob(payload)
const companyId = '11111111-1111-4111-8111-111111111111'

function authorize(client: QueryClient, abilities = ['accounting.read'], actor = 1) {
  const access = createEmptyCurrentTenantAccessState(companyId)

  access.data.abilities = abilities
  client.setQueryData(['auth', 'me'], { user: { id: actor, company: { id: companyId } } })
  client.setQueryData(['auth', 'tenant-access'], access)

  return access
}

test('only designated 409s block reports, including JSON received as a file', async () => {
  assert.ok(isReportDateReview(conflict(payload)))
  await assert.rejects(rejectReportDownload(conflict(blob)), isReportDateReview)
  assert.equal(isReportDateReview(conflict(amount)), false)
  assert.equal(reportReviewGuidance(conflict(amount)), reportAmountGuidance)
  assert.equal(retryAuthorizedRead(0, conflict(amount)), false)
  await assert.rejects(rejectReportDownload(conflict(asBlob(amount))), error =>
    reportReviewGuidance(error) === reportAmountGuidance)

  for (const error of [
    conflict(payload, 422), conflict(blob, 500), conflict(amount, 500), conflict({ message: payload.message }),
    conflict(new Blob(['not JSON'])), conflict(new Blob(['{"code":"stale_report"}']))
  ]) {
    assert.equal(isReportDateReview(error), false)
    assert.equal(reportReviewGuidance(error), undefined)
    await assert.rejects(rejectReportDownload(error), thrown => thrown === error)
  }

  const state = { ready: false, paused: false, error: false, downloadError: true, staleDownload: true, data: [] }
  const stale = renderToStaticMarkup(<ReportNotice report={state} />)

  assert.match(stale, /The report changed/)
  assert.match(stale, /Showing the last successful result/)
  assert.doesNotMatch(stale, /invalid date/)
  assert.equal(retryLedgerRead(0, conflict(payload)), false)
  assert.equal(retryLedgerRead(0, new Error('offline')), true)
})

test('fund activity distinguishes filtered, out-of-range, unfiltered and offline results', () => {
  const filtered = fundLineLabels(true, undefined, 1, true)

  assert.equal(filtered.account, 'Filtered account')
  assert.match(filtered.empty, /this account/)
  assert.match(fundLineLabels(true, undefined, 2, true).empty, /this page/)
  assert.match(fundLineLabels(false, undefined, 3, false).empty, /earlier page/)
  assert.equal(fundLineLabels(false, undefined, 1, true).account, 'All accounts')
  assert.match(renderToStaticMarkup(<FundOfflineNotice cached />), /Offline.*stale.*Export is unavailable/)
  assert.doesNotMatch(renderToStaticMarkup(<FundOfflineNotice cached={false} />), /last successful/)
})

for (const [body, guidance] of [[payload, reportDateGuidance], [amount, reportAmountGuidance]] as const) {
test(`${body.code}: a second export error and older cache cannot release held figures`, () => {
  function Probe() {
    const [step, setStep] = useState(0)

    const review = useLedgerReview({
      error: step === 1 ? new Error('offline') : null,
      errorUpdatedAt: 15,
      isSuccess: step !== 1,
      dataUpdatedAt: step === 3 ? 30 : 10
    }, step === 0 ? { message: guidance, at: 20 } : undefined)

    if (step < 3) {
      assert.equal(review, guidance)
      setStep(step + 1)
    } else assert.equal(review, undefined)

    return null
  }

  renderToStaticMarkup(<Probe />)
})

test(`${body.code}: a failed report refresh withdraws cached figures, applied filters, print and export until recovery`, async t => {
  const client = new QueryClient({ defaultOptions: { queries: { refetchOnMount: false } } })
  const access = authorize(client)
  let blocked = false

  t.after(() => client.clear())

  function Probe() {
    const report = useSubmittedReport('trialBalance', companyId, { date: '2026-12-01' }, true, async () => {
      if (blocked) throw conflict(body)

      return 'previous figures'
    })

    if (blocked) {
      assert.equal(report.ready, false)
      assert.equal(report.applied, undefined)
      assert.equal(report.data, undefined)
      report.print()
    }

    return <><ReportNotice report={report} />{report.ready && report.data}</>
  }

  const render = () => renderToStaticMarkup(
    <QueryClientProvider client={client}>
      <CurrentTenantAccessProvider initialState={access}><Probe /></CurrentTenantAccessProvider>
    </QueryClientProvider>
  )

  render()
  const query = client.getQueryCache().find({ queryKey: ['trialBalance'], exact: false })!

  await query.fetch()
  assert.match(render(), /previous figures/)
  blocked = true
  await assert.rejects(query.fetch(), error => reportReviewGuidance(error) === guidance)
  assert.ok(query.state.data)
  const notice = render()

  assert.ok(notice.includes(guidance))
  assert.match(notice, /Printing and export are unavailable/)
  assert.doesNotMatch(notice, /previous figures|last successful|report changed/i)
  blocked = false
  await query.fetch()
  assert.match(render(), /previous figures/)
})

test(`${body.code}: dashboard and fund reads do not retry; fund CSV recognizes the same hold`, async t => {
  const original = laravelBrowserClient.defaults.adapter
  const client = new QueryClient({ defaultOptions: { queries: { retryDelay: 0 } } })
  const company = crypto.randomUUID()
  const access = createEmptyCurrentTenantAccessState(company)
  let calls = 0

  t.after(() => {
    client.clear()
    laravelBrowserClient.defaults.adapter = original
  })
  access.data.fullAccess = true
  client.setQueryData(['auth', 'me'], { user: { id: 1, company: { id: company } } })

  laravelBrowserClient.defaults.adapter = async config => {
    calls++
    throw { ...conflict(config.responseType === 'blob' ? asBlob(body) : body), config }
  }

  function Probe() {
    useAccountingOverview()
    useFundSourceActivityQuery('fund', {})

    return null
  }

  renderToStaticMarkup(
    <QueryClientProvider client={client}>
      <CurrentTenantAccessProvider initialState={access}><Probe /></CurrentTenantAccessProvider>
    </QueryClientProvider>
  )

  for (const key of ['fund-sources', 'accountingDashboard']) {
    const query = client.getQueryCache().find({ queryKey: [key], exact: false })

    assert.ok(query)
    await assert.rejects(query.fetch(), error => reportReviewGuidance(error) === guidance)
  }

  await assert.rejects(downloadFundActivity('fund', '2026-01-01', '2026-02-01', company, 'a'.repeat(64)),
    error => reportReviewGuidance(error) === guidance)
  assert.equal(calls, 3)
  assert.ok(client.getQueryData(['auth', 'me']))
})
}

test('accounting and fund scopes follow live permissions, actor, company, and successful access checks', async t => {
  const client = new QueryClient()

  t.after(() => client.clear())
  authorize(client, ['journal.read'])
  assert.equal(ledgerScope(client, companyId), undefined)
  assert.ok(ledgerScope(client, companyId, true))
  authorize(client)
  const first = ledgerScope(client, companyId)

  assert.ok(first)
  assert.equal(ledgerScope(client, companyId, true), first)
  assert.equal(ledgerScope(client, 'different-company', true), undefined)
  authorize(client, ['accounting.read'], 2)
  assert.notEqual(ledgerScope(client, companyId), first)
  const access = authorize(client)

  client.setQueryData(['auth', 'tenant-access'], {
    data: { ...access.data, fullAccess: true, disabledModules: ['journal', 'accounting'] }
  })
  assert.equal(ledgerScope(client, companyId, true), undefined)
  authorize(client)
  await client.invalidateQueries({ queryKey: ['auth', 'tenant-access'], refetchType: 'none' })
  assert.equal(ledgerScope(client, companyId), undefined)
  client.clear()
  assert.equal(ledgerScope(client, companyId, true), undefined)
})

test('fund export checks live activity status, exact snapshot and actor before a late CSV can click', async t => {
  const client = new QueryClient({ defaultOptions: { queries: { refetchOnMount: false } } })
  const access = authorize(client, ['journal.read'])
  const filters = { dateFrom: '2026-01-01', dateTo: '2026-01-31' }
  const version = 'a'.repeat(64)
  const snapshot = { version, accounts: [], fundSource: { id: 'fund' }, period: { from: filters.dateFrom, to: filters.dateTo } }
  let current!: () => boolean

  t.after(() => client.clear())

  function Probe() {
    const activity = useFundSourceActivityQuery('fund', filters)

    current = activity.current

    return <>{activity.data?.fundSource.id}</>
  }

  const render = () => renderToStaticMarkup(
    <QueryClientProvider client={client}>
      <CurrentTenantAccessProvider initialState={access}><Probe /></CurrentTenantAccessProvider>
    </QueryClientProvider>
  )

  render()
  const query = client.getQueryCache().find({ queryKey: ['fund-sources'], exact: false })!

  client.setQueryData(query.queryKey, snapshot)
  assert.equal(render(), 'fund')
  assert.ok(current())
  client.setQueryData(query.queryKey, { ...snapshot })
  assert.equal(current(), false)
  render()
  assert.ok(current())
  const adapter = laravelBrowserClient.defaults.adapter
  const pendingCsv = Promise.withResolvers<Blob>()

  t.after(() => { laravelBrowserClient.defaults.adapter = adapter })

  laravelBrowserClient.defaults.adapter = async config => {
    assert.equal(config.headers.get('X-Report-Version'), version)

    return { config, headers: { 'x-report-version': version }, status: 200, statusText: 'OK', data: await pendingCsv.promise }
  }

  const file = downloadFundActivity('fund', filters.dateFrom, filters.dateTo, companyId, version)
  const late = Promise.withResolvers<never>()
  const refresh = client.fetchQuery({ queryKey: query.queryKey, queryFn: () => late.promise, retry: false })

  assert.equal(current(), false)
  late.reject(conflict(amount))
  await assert.rejects(refresh, error => reportReviewGuidance(error) === reportAmountGuidance)
  pendingCsv.resolve(new Blob(['account,debit,credit'], { type: 'text/csv' }))
  assert.equal((await file).type, 'text/csv')
  assert.equal(current(), false)
  assert.equal(render(), '')
  client.setQueryData(query.queryKey, snapshot)
  render()
  assert.ok(current())
  authorize(client, ['journal.read'], 2)
  assert.equal(current(), false)
  assert.equal(render(), '')
  authorize(client, [])
  assert.equal(render(), '')
})

test('access denial and disabled scopes withdraw reports and dashboard figures; transport failures warn', async t => {
  const client = new QueryClient({ defaultOptions: { queries: { refetchOnMount: false } } })
  const access = authorize(client)
  let enabled = true

  t.after(() => client.clear())

  function Probe() {
    const report = useSubmittedReport('trialBalance', companyId, {}, enabled, async () => 'private report')
    const { metrics } = useAccountingOverview()

    if (!report.ready) report.print()

    return <><ReportNotice report={report} />{report.data}{metrics.data && 'private dashboard'}</>
  }

  const render = () => renderToStaticMarkup(
    <QueryClientProvider client={client}>
      <CurrentTenantAccessProvider initialState={access}><Probe /></CurrentTenantAccessProvider>
    </QueryClientProvider>
  )

  render()
  const reports = client.getQueryCache().find({ queryKey: ['trialBalance'], exact: false })!
  const dashboard = client.getQueryCache().find({ queryKey: ['accountingDashboard'], exact: false })!

  function seed() {
    client.setQueryData(reports.queryKey, { filters: {}, data: 'private report' })
    client.setQueryData(dashboard.queryKey, { months: [] })
    assert.match(render(), /private reportprivate dashboard/)
  }

  async function fail(error: unknown) {
    for (const { queryKey } of [reports, dashboard]) {
      await assert.rejects(client.fetchQuery({
        queryKey, staleTime: 0, retry: false, queryFn: async () => { throw error }
      }))
    }
  }

  seed()
  await fail(new Error('offline'))
  assert.match(render(), /Showing the last successful result.*private reportprivate dashboard/)

  for (const body of [payload, amount]) {
    seed()
    await fail(conflict(body))
    assert.doesNotMatch(render(), /private|last successful/)
  }

  for (const status of [401, 403]) {
    seed()
    const error = conflict({}, status)

    assert.equal(retryAuthorizedRead(0, error), false)
    await fail(error)
    assert.ok(render().includes(reportAccessGuidance))
    assert.doesNotMatch(render(), /private|last successful/)
  }

  seed()
  enabled = false
  assert.doesNotMatch(render(), /private report/)
  enabled = true
  authorize(client, ['journal.read'])
  assert.doesNotMatch(render(), /private/)
})
