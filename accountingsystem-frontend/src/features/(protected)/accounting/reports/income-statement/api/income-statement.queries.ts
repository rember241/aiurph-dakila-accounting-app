import type { ReportContext } from '../../report-request'
import { useExportableReport } from '../../useSubmittedReport'
import type {
  DownloadIncomeStatementQuery,
  GenerateIncomeStatementQuery
} from '@/features/(protected)/accounting/reports/income-statement/model/income-statement.types'
import {
  downloadIncomeStatement,
  generateIncomeStatement
} from '@/features/(protected)/accounting/reports/income-statement/api/income-statement.api'

async function load(query: GenerateIncomeStatementQuery, context: ReportContext) {
  const { data, version, currencyReview } = await generateIncomeStatement(query, context)

  if (typeof data.isPartial !== 'boolean') throw new Error('Missing statement scope')

  return { data, version, currencyReview }
}

async function download(query: DownloadIncomeStatementQuery, version: string, context: ReportContext) {
  const blob = await downloadIncomeStatement(query, version, context)

  const filename =
    query.startDate === query.endDate
      ? `Income_Statement_${query.startDate}.${query.fileType}`
      : `Income_Statement_${query.startDate}-${query.endDate}.${query.fileType}`

  return { blob, filename }
}

export function useGenerateIncomeStatementQuery(
  companyId: string,
  query: GenerateIncomeStatementQuery,
  enabled: boolean
) {
  return useExportableReport('incomeStatement', companyId, query, enabled, load, download)
}
