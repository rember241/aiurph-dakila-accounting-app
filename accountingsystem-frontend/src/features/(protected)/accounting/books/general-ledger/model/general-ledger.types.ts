import type { ReportAmount, ReportTransaction } from '@/features/(protected)/accounting/reports/report-money'
import type {
  CoreType
} from '@/features/(protected)/accounting/setup/chart-of-accounts/model/accounts.types'

// Type for querying accounts in the general ledger accounts page
export type GeneralLedgerAccountQuery = {
  startDate: string
  endDate: string
  accountIds: string[]
}

// Type for the accounts table in the general ledger page
export type GeneralLedgerAccount = {
  id: string
  code: string
  name: string
  type: CoreType // Account core types
  normalBalance: 'debit' | 'credit'
  openingBalance: ReportAmount
  debit: ReportAmount
  credit: ReportAmount
  balance: ReportAmount
  transactions: ReportTransaction[]
}
