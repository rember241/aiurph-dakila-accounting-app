import type { ReportTransaction } from '@/features/(protected)/accounting/reports/report-money'

// Type for the query parameters to generate the income statement report
export type GenerateIncomeStatementQuery = {
  startDate: string
  endDate: string
  accountIds: string[]
  compareWith: 'period' | 'fiscalYear' | 'specific' | ''
  numberOfPeriods: number
  compareStartDate: string
  compareEndDate: string
}

// Query parameters for downloading the income statement report
export type DownloadIncomeStatementQuery = GenerateIncomeStatementQuery & { fileType: 'pdf' | 'csv' | 'xlsx' }

// Type for each account in the income statement table
export type IncomeStatementAccount = {
  id: string
  code: string
  name: string
  type: 'revenue' | 'expense'
  normalBalance: 'debit' | 'credit'
  isContra: boolean
  balance: string
  transactions: ReportTransaction<string>[]
  previousBalances?: string[]
}

// Shape of the API response when generating the income statement report
export type GenerateIncomeStatementResponse = {
  isPartial: boolean
  labels: string[] // Date labels on the report header
  accounts: IncomeStatementAccount[]
  totalRevenue: string[]
  totalExpense: string[]
  netTotal: string[]
}
