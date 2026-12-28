import type { ReportContext } from '../../report-request'
import { useExportableReport } from '../../useSubmittedReport'
import { earningsComparisonSchema } from '../model/balance-sheet.types'
import type {
  DownloadBalanceSheetQuery,
  GenerateBalanceSheetQuery
} from '@/features/(protected)/accounting/reports/balance-sheet/model/balance-sheet.types'
import {
  downloadBalanceSheet,
  fetchBalanceSheet
} from '@/features/(protected)/accounting/reports/balance-sheet/api/balance-sheet.api'

async function load(query: GenerateBalanceSheetQuery, context: ReportContext) {
  const { data: response, version, currencyReview } = await fetchBalanceSheet(query, context)
  const earningsComparison = earningsComparisonSchema.parse(response.earningsComparison)

  if (typeof response.isPartial !== 'boolean' || earningsComparison[0].date !== query.date) {
    throw new Error('Invalid balance sheet comparison')
  }

  const data = { ...response, earningsComparison }

  return { data, version, currencyReview }
}

async function download(query: DownloadBalanceSheetQuery, version: string, context: ReportContext) {
  const blob = await downloadBalanceSheet(query, version, context)
  const filename = `Balance_Sheet_${query.date}.${query.fileType}`

  return { blob, filename }
}

export function useBalanceSheetQuery(companyId: string, query: GenerateBalanceSheetQuery, enabled: boolean) {
  return useExportableReport('balanceSheet', companyId, query, enabled, load, download)
}
