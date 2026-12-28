import { z } from 'zod'

import type { ReportTransaction } from '@/features/(protected)/accounting/reports/report-money'

// Type for the query parameters to generate the balance sheet report
export type GenerateBalanceSheetQuery = {
  date: string
  accountIds: string[]
  compareWith: 'period' | 'fiscalYear' | 'specific' | ''
  numberOfPeriods: number
  compareDate: string
}

// Query parameters for downloading the balance sheet report
export type DownloadBalanceSheetQuery = GenerateBalanceSheetQuery & { fileType: 'pdf' | 'csv' | 'xlsx' }

// Type for each account in the Balance Sheet table
export type BalanceSheetAccount = {
  id: string
  code: string
  name: string
  coreType: 'asset' | 'liability' | 'equity'
  accountType: string // Defines whether an account is a current or non-current asset/liability or just an equity
  isContra: boolean
  normalBalance: 'debit' | 'credit'
  balance: string
  transactions: ReportTransaction<string>[]
  previousBalances?: string[]
}

const amount = z.string().regex(/^-?\d+(?:\.\d+)?$/)

export const earningsComparisonSchema = z
  .array(
    z.object({
      date: z.iso.date(),
      fiscalYearStart: z.iso.date().nullable(),
      currentEarnings: amount,
      unclosedPriorEarnings: amount.nullable(),
      reportedEquity: amount,
      equityIncludingUnclosedPrior: amount.nullable()
    })
  )
  .min(1)

export type EarningsComparison = z.infer<typeof earningsComparisonSchema>

export type GenerateBalanceSheetResponse = {
  isPartial: boolean
  earningsComparison: EarningsComparison
  labels: string[] // Date labels on the report header
  accounts: BalanceSheetAccount[]
  totalCurrentAssets: string[]
  totalNonCurrentAssets: string[]
  totalAssets: string[]
  totalCurrentLiabilities: string[]
  totalNonCurrentLiabilities: string[]
  totalLiabilities: string[]
  totalEquities: string[]
  totalLiabilitiesEquities: string[]
}
