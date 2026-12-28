import type { ReportContext } from '../../../reports/report-request'
import { versioned } from '../../../reports/report-version'
import { setupRequest } from '../../../setup/setup-company'
import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'

import type {
  GeneralLedgerAccount,
  GeneralLedgerAccountQuery
} from '@/features/(protected)/accounting/books/general-ledger/model/general-ledger.types'

/**
 * Retrieves account data for the general ledger account page from the backend server
 *
 * @param {GeneralLedgerAccountQuery} query Includes the date ranges and account IDs
 */
export async function fetchGeneralLedgerAccounts(
  query: GeneralLedgerAccountQuery,
  { companyId, signal }: ReportContext
) {
  const queryString = toQueryString(query)

  const response = await laravelBrowserClient.get<GeneralLedgerAccount[]>(
    `/api/v1/general-ledger/accounts?${queryString}`,
    setupRequest(companyId, signal)
  )

  return versioned(response)
}

/**
 * Parses the fields from the GeneralLedgerAccountQuery
 * into a URL-encoded query string.
 *
 * @param query
 */
function toQueryString(query: GeneralLedgerAccountQuery): string {
  const queryParameters = new URLSearchParams()

  queryParameters.set('startDate', query.startDate)
  queryParameters.set('endDate', query.endDate)

  query.accountIds.forEach(id => {
    queryParameters.append('accountIds[]', id)
  })

  return queryParameters.toString()
}
