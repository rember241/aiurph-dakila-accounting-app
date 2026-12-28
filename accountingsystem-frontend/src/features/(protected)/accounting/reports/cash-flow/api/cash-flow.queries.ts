import { z } from 'zod'

import { isReportAmount } from '@/features/(protected)/accounting/reports/report-money'
import { ReportChangedError } from '../../report-request'
import { useSubmittedReport } from '../../useSubmittedReport'
import type { CashFlowData, CashFlowQuery } from '../model/cash-flow.types'
import { fetchCashFlow } from '@/features/(protected)/accounting/reports/cash-flow/api/cash-flow.api'

const date = z.iso.date()

export function validateCashFlow(data: CashFlowData, filters: CashFlowQuery) {
  const { period, comparison, comparisonPeriod } = data

  const invalidComparison =
    comparisonPeriod &&
    (comparisonPeriod.mode !== (filters.comparisonMode ?? 'previous_period') ||
      !date.safeParse(comparisonPeriod.startDate).success ||
      !date.safeParse(comparisonPeriod.endDate).success ||
      comparisonPeriod.startDate > comparisonPeriod.endDate ||
      (comparisonPeriod.mode === 'custom' &&
        (comparisonPeriod.startDate !== filters.comparisonStartDate ||
          comparisonPeriod.endDate !== filters.comparisonEndDate)))

  if (
    period?.startDate !== filters.startDate ||
    period.endDate !== filters.endDate ||
    !!comparison !== !!filters.compareEnabled ||
    !!comparisonPeriod !== !!filters.compareEnabled ||
    invalidComparison
  ) {
    throw new ReportChangedError('Cash flow periods do not match the requested dates.')
  }

  for (const row of [data, comparison]) {
    if (!row) continue

    const totals = [
      row.openingBalance,
      row.netChange,
      row.endingBalance,
      row.operatingTotal,
      row.investingTotal,
      row.financingTotal
    ]

    if (
      !totals.every(isReportAmount) ||
      (row.reconciliationDifference != null && !isReportAmount(row.reconciliationDifference))
    ) {
      throw new Error('Invalid cash flow statement')
    }
  }
}

export function useCashFlowQuery(companyId: string, query: CashFlowQuery, enabled: boolean) {
  return useSubmittedReport('cashFlow', companyId, query, enabled, async (filters, context) => {
    const { data, currencyReview, currencyCode } = await fetchCashFlow(filters, context)

    validateCashFlow(data, filters)

    return { ...data, currencyReview, currencyCode }
  })
}
