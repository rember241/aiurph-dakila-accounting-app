import { isReportAmount } from '@/features/(protected)/accounting/reports/report-money'
import { useSubmittedReport } from '@/features/(protected)/accounting/reports/useSubmittedReport'
import { reportAccounts } from '@/features/(protected)/accounting/reports/report-accounts'
import { isPartialStatement } from '@/features/(protected)/accounting/reports/report-request'
import { fetchAccountsTree } from '@/features/(protected)/accounting/setup/chart-of-accounts/api/accounts.api'
import {
  getAccountFilterQuery,
  type AccountFilter,
  type AccountGroup
} from '@/features/(protected)/accounting/setup/chart-of-accounts/model/accounts.types'
import { fetchGeneralLedgerAccounts } from '@/features/(protected)/accounting/books/general-ledger/api/general-ledger.api'

type LedgerFilters = {
  startDate: string
  endDate: string
  filter: AccountFilter
  accountIds: string[] | null
}

export function useGeneralLedgerAccountsQuery(companyId: string, all: AccountGroup[], initial: LedgerFilters) {
  return useSubmittedReport('generalLedger', companyId, initial, all.length > 0, async (filters, context) => {
    const { type, category } = getAccountFilterQuery(filters.filter)
    let options = type ? all.filter(account => account.type === type) : all

    // Category matching uses server-side detail codes and legacy parent names.
    if (category) {
      const tree = await fetchAccountsTree({ category, is_posting: true }, context.companyId, context.signal)

      context.signal.throwIfAborted()
      options = reportAccounts(tree.data)
    }

    const accountIds = filters.accountIds ?? options.map(account => account.id)
    const { startDate, endDate } = filters

    const snapshot = accountIds.length
      ? await fetchGeneralLedgerAccounts({ startDate, endDate, accountIds }, context)
      : undefined

    const rows = snapshot?.data ?? []

    if (
      !Array.isArray(rows) ||
      isPartialStatement(accountIds, rows) ||
      rows.some(
        row =>
          !Array.isArray(row.transactions) ||
          ![row.openingBalance, row.debit, row.credit, row.balance].every(isReportAmount)
      )
    ) {
      throw new Error('Incomplete general ledger')
    }

    return { options, rows, partial: isPartialStatement(accountIds, all), currencyReview: snapshot?.currencyReview, currencyCode: snapshot?.currencyCode }
  })
}
