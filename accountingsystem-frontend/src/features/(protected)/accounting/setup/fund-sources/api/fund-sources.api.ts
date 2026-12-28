import { isAxiosError } from 'axios'

import { setupRequest } from '../../setup-company'
import { rejectReportDownload } from '../../../reports/report-date-review'
import { verifiedFile, versioned } from '../../../reports/report-version'
import { readFundActivity } from '../model/fund-sources.schema'
import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'

import type {
  FundSourceActivity,
  FundSourceActivityQuery,
  FundSourceColumn,
  FundSourcesQuery,
  FundSourceSubmitValues,
  ModifiedFundSource,
  Paginated
} from '@/features/(protected)/accounting/setup/fund-sources/model/fund-sources.types'

/**
 * Retrieves all fund sources data from the backend server
 *
 * @param {FundSourcesQuery} query
 */
export async function fetchFundSources(
  query: FundSourcesQuery,
  companyId: string,
  signal?: AbortSignal
): Promise<Paginated<FundSourceColumn>> {
  const queryString = toQueryString(query)

  const response = await laravelBrowserClient.get(
    `/api/v1/fund-sources?${queryString}`,
    setupRequest(companyId, signal)
  )

  // Only return paginated data when isPaginated is set to true
  if (query.isPaginated) return response.data as Paginated<FundSourceColumn>

  return response.data
}

/**
 * Creates a new fund source
 *
 * @param {FundSourceSubmitValues} newFundSource - The validated data entered from a "New Fund Source" form
 */
export async function createFundSource(newFundSource: FundSourceSubmitValues, companyId: string) {
  const response = await laravelBrowserClient.post('/api/v1/fund-sources', newFundSource, setupRequest(companyId))

  return response.data
}

/**
 * Updates fund source data
 *
 * @param id The ID of the fund source to modify
 * @param data Contains the modified data for this fund source
 */
export async function editFundSource({ id, data }: ModifiedFundSource, companyId: string) {
  const response = await laravelBrowserClient.patch(`/api/v1/fund-sources/${id}`, data, setupRequest(companyId))

  return response.data
}

/**
 * Permanently deletes or soft deletes fund sources data
 * depending on if they've been used in journal entries or not
 *
 * @param fundSourceId The ID of the fund source to softly delete or permanently delete
 */
export async function deleteFundSource(fundSourceId: string, companyId: string) {
  const response = await laravelBrowserClient.delete(`/api/v1/fund-sources/${fundSourceId}`, setupRequest(companyId))

  return response.data
}

/**
 * Retrieves posted journal activity for one fund source.
 *
 * This is movement for the selected period only - the backend does not
 * compute a fund balance, fund equity or available cash.
 *
 * @param fundSourceId The fund source whose activity is being read
 * @param query Optional date range and pagination parameters
 */
export async function fetchFundSourceActivity(
  fundSourceId: string,
  query: FundSourceActivityQuery,
  companyId: string,
  signal?: AbortSignal
): Promise<FundSourceActivity> {
  const queryParameters = new URLSearchParams()

  if (query.dateFrom) queryParameters.set('date_from', query.dateFrom)
  if (query.dateTo) queryParameters.set('date_to', query.dateTo)
  if (query.lineAccountId) queryParameters.set('line_account_id', query.lineAccountId)
  if (query.page) queryParameters.set('page', String(query.page))
  if (query.perPage) queryParameters.set('per_page', String(query.perPage))

  const response = await laravelBrowserClient.get(
    `/api/v1/fund-sources/${fundSourceId}/activity?${queryParameters.toString()}`,
    setupRequest(companyId, signal)
  )

  const { data, version, currencyReview } = versioned(response)

  return { ...readFundActivity(data, fundSourceId, query), version, currencyReview }
}

export async function downloadFundActivity(
  id: string,
  from: string,
  to: string,
  companyId: string,
  version: string,
  signal?: AbortSignal
) {
  if (!/^[0-9a-f]{64}$/.test(version)) throw new Error('Invalid report snapshot')

  const response = await laravelBrowserClient.get<Blob>(`/api/v1/fund-sources/${id}/activity/accounts.csv`, {
    headers: { ...setupRequest(companyId, signal).headers, 'X-Report-Version': version },
    signal,
    params: { date_from: from, date_to: to },
    responseType: 'blob'
  }).catch(rejectReportDownload)

  signal?.throwIfAborted()
  const file = verifiedFile(response, version)

  if (!file.size || file.type.split(';')[0] !== 'text/csv') throw new Error('Expected a CSV file')

  return file
}

/**
 * Extracts Laravel field validation errors from a failed mutation.
 */
export function fundSourceFieldErrors(error: unknown) {
  if (!isAxiosError<{ errors?: Record<string, string[]> }>(error)) return {}

  return error.response?.data?.errors ?? {}
}

/**
 * Returns the most specific message available for a failed fund source call.
 */
export function fundSourceError(error: unknown, fallback: string) {
  if (!isAxiosError<{ message?: string }>(error)) return fallback

  const fieldMessage = Object.values(fundSourceFieldErrors(error)).flat()[0]

  return fieldMessage ?? error.response?.data?.message ?? fallback
}

/**
 * Converts a fund source query object into a URL-encoded query string.
 * Empty or undefined properties in the query object are excluded
 * from the resulting string.
 *
 * @param {FundSourcesQuery} query
 * @returns {string}
 */
function toQueryString(query: FundSourcesQuery): string {
  const queryParameters = new URLSearchParams()

  if (query.sort) queryParameters.set('sort', query.sort)
  if (query.order) queryParameters.set('order', query.order)
  if (query.search) queryParameters.set('search', query.search)
  if (query.status) queryParameters.set('status', query.status)
  if (query.perPage) queryParameters.set('per_page', String(query.perPage))
  if (query.currentPage) queryParameters.set('page', String(query.currentPage))
  if (query.isPaginated !== undefined) queryParameters.set('is_paginated', String(query.isPaginated))

  return queryParameters.toString()
}
