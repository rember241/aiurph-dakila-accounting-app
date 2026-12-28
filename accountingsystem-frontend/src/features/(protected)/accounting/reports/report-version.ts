import type { AxiosResponse } from 'axios'

import { ReportChangedError } from './report-request'

export function requireVersion(version: unknown) {
  if (typeof version !== 'string' || !/^[0-9a-f]{64}$/.test(version))
    throw new ReportChangedError('Invalid report snapshot: missing or invalid version')

  return version
}

export function versioned<Data>({ data, headers }: AxiosResponse<Data>) {
  if (data == null) throw new ReportChangedError('Invalid report snapshot')

  const version = requireVersion(headers['x-report-version'])
  const currencyReview = headers['x-report-currency-review']

  if (currencyReview != null && (typeof currencyReview !== 'string' || !currencyReview.trim())) {
    throw new ReportChangedError('Invalid report currency review')
  }

  return { data, version, currencyReview: currencyReview ?? undefined }
}

export function verifiedFile(response: AxiosResponse<Blob>, expected: string) {
  const { data, version } = versioned(response)

  if (version !== expected) throw new ReportChangedError('Unexpected report version')

  return data
}
