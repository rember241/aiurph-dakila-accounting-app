import type { ReportContext } from '../../report-request'
import { setupRequest } from '../../../setup/setup-company'
import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'
import { requireVersion, verifiedFile, versioned } from '../../report-version'

import type {
  TrialBalanceAccount,
  GenerateTrialBalanceQuery,
  DownloadTrialBalanceQuery
} from '@/features/(protected)/accounting/reports/trial-balance/model/trial-balance.types'

// Accepted types for the toQueryString function
type QueryTypes = GenerateTrialBalanceQuery | DownloadTrialBalanceQuery

// Map for changing the accept header in the downloadTrialBalance function based on the entered file type
const acceptHeader = new Map([
  ['pdf', 'application/pdf'],
  ['xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
  ['csv', 'text/csv']
])

/**
 * Retrieves account data for the Trial Balance report from the backend server
 *
 * @param {GenerateTrialBalanceQuery} query Includes the date
 */
export async function fetchTrialBalance(query: GenerateTrialBalanceQuery, { companyId, signal }: ReportContext) {
  const queryString = toQueryString(query)

  const response = await laravelBrowserClient.get<TrialBalanceAccount[]>(
    `/api/v1/trial-balance?${queryString}`,
    setupRequest(companyId, signal)
  )

  return versioned(response)
}

export async function downloadTrialBalance(
  query: DownloadTrialBalanceQuery,
  version: string,
  { companyId, signal }: ReportContext
): Promise<Blob> {
  const queryString = toQueryString(query)

  const response = await laravelBrowserClient.get(`/api/v1/trial-balance/download?${queryString}`, {
    signal,
    headers: {
      ...setupRequest(companyId, signal).headers,
      'X-Report-Version': requireVersion(version),
      Accept: acceptHeader.get(query.fileType)
    },
    responseType: 'blob'
  })

  return verifiedFile(response, version)
}

/**
 * Parses the fields from the Trial Balance
 * query into a URL-encoded string
 *
 * @param query
 */
function toQueryString(query: QueryTypes): string {
  const queryParameters = new URLSearchParams()

  queryParameters.set('date', query.date)

  // Only parsed when trying to download the trial balance
  if ('fileType' in query) queryParameters.set('fileType', query.fileType)

  return queryParameters.toString()
}
