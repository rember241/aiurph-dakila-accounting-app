import assert from 'node:assert/strict'
import test from 'node:test'

import { renderToStaticMarkup } from 'react-dom/server'

import ReportHeader from '@components/app/Accounting/ReportHeader'
import { CurrencyReview } from '@components/app/Accounting/LedgerUnits'
import { cashFlowStatus } from '@/views/(protected)/accounting/reports/cash-flow/components/CashFlowReportView'
import { reportCurrency } from '@/features/(protected)/accounting/reports/report-version'

const balanced = {
  openingBalance: 0, netChange: 100.25, endingBalance: 100.25, items: [],
  operatingTotal: 100.25, investingTotal: 0, financingTotal: 0, reconciliationDifference: 0
}

test('the cash flow header requires both reliable denomination and independently reconciled periods', () => {
  const confirmed = { 'x-report-currency-status': 'confirmed', 'x-report-currency-code': 'PHP' }

  const render = (headers: Record<string, string>, difference = 0) => {
    const currency = reportCurrency(headers)
    const status = cashFlowStatus({ ...balanced, ...currency, comparison: { ...balanced, reconciliationDifference: difference } })

    return renderToStaticMarkup(
      <>
        <ReportHeader companyName='Sample' reportType='Cash Flow' dateText='February' isLoading={false} status={status} />
        <CurrencyReview code={currency.currencyCode} message={currency.currencyReview} />
      </>
    )
  }

  assert.match(render(confirmed), /Reconciled/)
  assert.match(render(confirmed), /Amounts in PHP/)
  assert.match(render(confirmed, 0.01), /Review required/)

  for (const headers of [{}, { ...confirmed, 'x-report-currency-review': 'Conflict' }]) {
    const html = render(headers)

    assert.match(html, /Review required/)
    assert.match(html, /without conversion/)
    assert.doesNotMatch(html, /Reconciled|₱/)
  }
})
