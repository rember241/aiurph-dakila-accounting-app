import { isReportAmount } from '@/features/(protected)/accounting/reports/report-money'
import type { ReportContext } from '../../report-request'
import { useExportableReport } from '../../useSubmittedReport'
import type {
  DownloadTrialBalanceQuery,
  GenerateTrialBalanceQuery
} from '@/features/(protected)/accounting/reports/trial-balance/model/trial-balance.types'
import {
  downloadTrialBalance,
  fetchTrialBalance
} from '@/features/(protected)/accounting/reports/trial-balance/api/trial-balance.api'

async function download(query: DownloadTrialBalanceQuery, version: string, context: ReportContext) {
  const blob = await downloadTrialBalance(query, version, context)
  const filename = `Trial_Balance_${query.date}.${query.fileType}`

  return { blob, filename }
}

export function useTrialBalanceQuery(companyId: string, query: GenerateTrialBalanceQuery, enabled: boolean) {
  return useExportableReport(
    'trialBalance',
    companyId,
    query,
    enabled,
    async (filters, context) => {
      const { data: rows, version, currencyReview } = await fetchTrialBalance(filters, context)

      if (!Array.isArray(rows) || rows.some(row => !isReportAmount(row.debit) || !isReportAmount(row.credit))) {
        throw new Error('Invalid trial balance')
      }

      return { data: rows, version, currencyReview }
    },
    download
  )
}
