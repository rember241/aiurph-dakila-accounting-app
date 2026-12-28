import type { ReportAmount } from '@/features/(protected)/accounting/reports/report-money'

// Type for querying data in the Cash Flow page
export type CashFlowQuery = {
  startDate: string
  endDate: string
  compareEnabled?: boolean
  comparisonMode?: 'previous_period' | 'previous_year' | 'custom'
  comparisonStartDate?: string
  comparisonEndDate?: string
}

// Represents a single journal entry line contributing to a cash flow item
export type CashFlowTransaction = {
  id: string
  journalEntryId: string
  journalNumber: string
  date: string
  description: string
  amount: ReportAmount
}

// Represents an item/row in the cash flow statement
export type CashFlowItem = {
  accountId?: string
  accountName: string
  total: ReportAmount
  type: 'operating' | 'investing' | 'financing'
  transactions?: CashFlowTransaction[]
}

export type CashFlowUnmappedTransaction = {
  journalEntryId: string
  journalNumber: string
  entryDate: string
  referenceNumber?: string | null
  amount: ReportAmount
  reason: string
  accounts: Array<{
    accountId: string
    accountName: string
    lineType: 'debit' | 'credit'
    amount: ReportAmount
  }>
}

export type CashFlowUnmappedAccount = {
  accountId: string
  accountName: string
  accountType: string
  accountTypeCode?: string | null
  detailTypeCode?: string | null
}

export type CashFlowPeriod = {
  startDate: string
  endDate: string
  mode?: 'previous_period' | 'previous_year' | 'custom'
}

export type CashFlowComparisonLine = {
  accountId?: string | null
  accountName: string
  currentAmount: ReportAmount
  previousAmount: ReportAmount | null
  varianceAmount: ReportAmount | null
  variancePercent: number | null
  transactions?: CashFlowTransaction[]
}

export type CashFlowSection = {
  key: 'operating' | 'investing' | 'financing'
  label: string
  lines: CashFlowComparisonLine[]
  currentTotal: ReportAmount
  previousTotal: ReportAmount | null
  varianceAmount: ReportAmount | null
  variancePercent: number | null
}

export type CashFlowSummary = {
  openingCashCurrent: ReportAmount
  netCashFlowCurrent: ReportAmount
  endingCashCurrent: ReportAmount
  openingCashPrevious: ReportAmount | null
  netCashFlowPrevious: ReportAmount | null
  endingCashPrevious: ReportAmount | null
  reconciliationDifferenceCurrent?: ReportAmount
  reconciliationDifferencePrevious?: ReportAmount | null
  netCashFlowVariance: ReportAmount | null
  endingCashVariance: ReportAmount | null
}

// Type for the API response from the cash flow API
export type CashFlowData = {
  openingBalance: ReportAmount
  endingBalance: ReportAmount
  operatingTotal: ReportAmount
  investingTotal: ReportAmount
  financingTotal: ReportAmount
  netChange: ReportAmount
  items: CashFlowItem[]
  unmappedTransactions?: CashFlowUnmappedTransaction[]
  unmappedAccounts?: CashFlowUnmappedAccount[]
  warnings?: string[]
  reconciliationDifference?: ReportAmount
  period?: CashFlowPeriod
  comparisonPeriod?: CashFlowPeriod | null
  comparison?: CashFlowData | null
  sections?: CashFlowSection[]
  summary?: CashFlowSummary
  basis?: 'direct_cash_account_movement'
}
