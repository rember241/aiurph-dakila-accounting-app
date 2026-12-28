import type { AxiosResponse } from 'axios'

import { ReportChangedError } from './report-request'

export const unconfirmedCurrency = 'Currency has not been confirmed. Amounts are shown in ledger units without conversion.'

export function reportCurrency(headers: Record<string, unknown>) {
  const review = headers['x-report-currency-review']
  const confirmed = headers['x-report-currency-status'] === 'confirmed' && headers['x-report-currency-code'] === 'PHP'

  if (confirmed && review == null) return { currencyCode: 'PHP' as const, currencyReview: undefined }

  // Older servers can supply a qualification but cannot assert a denomination.
  const legacy = headers['x-report-currency-status'] == null && headers['x-report-currency-code'] == null

  return {
    currencyCode: null,
    currencyReview: legacy && typeof review === 'string' && review.trim() ? review : unconfirmedCurrency
  }
}

export function requireVersion(version: unknown) {
  if (typeof version !== 'string' || !/^[0-9a-f]{64}$/.test(version))
    throw new ReportChangedError('Invalid report snapshot: missing or invalid version')

  return version
}

export function versioned<Data>({ data, headers }: AxiosResponse<Data>) {
  if (data == null) throw new ReportChangedError('Invalid report snapshot')

  const version = requireVersion(headers['x-report-version'])

  return { data, version, ...reportCurrency(headers) }
}

export function verifiedFile(response: AxiosResponse<Blob>, expected: string) {
  const { data, version } = versioned(response)

  if (version !== expected) throw new ReportChangedError('Unexpected report version')

  return data
}
