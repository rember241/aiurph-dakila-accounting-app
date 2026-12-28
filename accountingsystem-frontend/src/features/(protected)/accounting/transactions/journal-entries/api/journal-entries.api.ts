import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'
import { companyRequest } from '@/lib/axios/company-request'
import type { FinancialRequest } from '@/features/(protected)/accounting/shared/financial-command'
import { journalReview, journalRow } from '../model/journal-entries.schema'

import type {
  JournalEntriesQuery,
  JournalEntryColumn,
  CreateEntrySubmitValues,
  ModifiedJournalEntry,
  Paginated,
  JournalDraft,
  ReviewedJournal
} from '@/features/(protected)/accounting/transactions/journal-entries/model/journal-entries.types'

/**
 * Retrieves all journal entry data from the backend server
 *
 * @param {JournalEntriesQuery} query
 * @return {Promise<Paginated<JournalEntryColumn>>}
 */
export async function fetchJournalEntries(query: JournalEntriesQuery, companyId: string, signal: AbortSignal) {
  const queryString = toQueryString(query)

  const response = await laravelBrowserClient.get<Paginated<JournalEntryColumn>>(
    `/api/v1/journal-entries?${queryString}`,
    companyRequest(companyId, signal)
  )

  const { data, meta } = response.data ?? {}
  const page = query.currentPage ?? 1
  const pageSize = query.perPage ?? 10

  if (
    !Number.isSafeInteger(meta?.total) ||
    meta.total < 0 ||
    meta.current_page !== page ||
    meta.per_page !== pageSize ||
    !Array.isArray(data) ||
    data.length !== Math.max(0, Math.min(pageSize, meta.total - (page - 1) * pageSize)) ||
    !data.every(entry => journalRow.safeParse(entry).success) ||
    (query.dateReview && data.some(entry => !entry.dateReviewRequired)) ||
    (query.amountReview && data.some(entry => !entry.amountReviewRequired)) ||
    new Set(data.map(entry => entry.id)).size !== data.length
  ) {
    throw new Error('Invalid journal register response.')
  }

  return response.data
}

export async function fetchJournalEntry(id: string, companyId: string, signal?: AbortSignal): Promise<JournalEntryColumn> {
  const response = await laravelBrowserClient.get<{ data: JournalEntryColumn }>(
    `/api/v1/journal-entries/${encodeURIComponent(id)}`,
    companyRequest(companyId, signal)
  )

  const entry = response.data?.data

  if (entry?.id !== id || !journalRow.safeParse(entry).success) throw new Error('Invalid journal detail response.')

  return entry
}

/**
 * Retrieves a single journal entry for editing
 *
 * @param {string} journalEntryId - The ID of the journal entry to be retrieved
 */
export async function fetchEntryForEdit(journalEntryId: string, companyId: string, signal?: AbortSignal) {
  const response = await laravelBrowserClient.get(
    `/api/v1/journal-entries/${encodeURIComponent(journalEntryId)}/edit`,
    companyRequest(companyId, signal)
  )

  if (
    !journalReview.safeParse(response.data).success ||
    response.data.id !== journalEntryId ||
    response.data.status !== 'draft' ||
    response.data.dateReviewRequired ||
    response.data.amountReviewRequired ||
    !Array.isArray(response.data.journalItems)
  ) {
    throw new Error('Only an existing draft may be edited.')
  }

  if (response.data.sourceLinked) throw new Error('Manage this entry from its source transaction.')

  return response.data as JournalDraft
}

type Confirmation = { message: string; data: { id: string; company_id: string } }

function confirmed(result: Confirmation, request: FinancialRequest, expectedId?: string) {
  if (
    !result?.data?.id || result.data.company_id !== request.headers['X-Company-ID'] ||
    (expectedId && result.data.id !== expectedId)
  ) {
    throw new Error('Unexpected journal response.')
  }

  return result
}

export async function createJournalEntry(newJournalEntry: CreateEntrySubmitValues, request: FinancialRequest) {
  const response = await laravelBrowserClient.post('/api/v1/journal-entries', newJournalEntry, request)

  return confirmed(response.data, request)
}

const reviewedTarget = journalReview.pick({ id: true, version: true })

function reviewedRequest(target: ReviewedJournal, request: FinancialRequest) {
  const { version } = reviewedTarget.parse(target)

  return { ...request, headers: { ...request.headers, 'X-Journal-Version': version } }
}

export async function editJournalEntry({ id, data, version }: ModifiedJournalEntry, request: FinancialRequest) {
  const response = await laravelBrowserClient.patch(
    `/api/v1/journal-entries/${id}`, data, reviewedRequest({ id, version }, request)
  )

  return confirmed(response.data, request, id)
}

export async function postJournalEntry(target: ReviewedJournal, request: FinancialRequest) {
  const response = await laravelBrowserClient.patch(
    `/api/v1/journal-entries/${target.id}/post`, null, reviewedRequest(target, request)
  )

  return confirmed(response.data, request, target.id)
}

export async function voidJournalEntry(target: ReviewedJournal, request: FinancialRequest) {
  const response = await laravelBrowserClient.patch(
    `/api/v1/journal-entries/${target.id}/void`, null, reviewedRequest(target, request)
  )

  return confirmed(response.data, request, target.id)
}

/**
 * Converts a journal query object into a URL-encoded query string.
 * Empty or undefined properties in the query object are excluded
 * from the resulting string.
 *
 * @param {JournalEntriesQuery} query
 * @returns {string}
 */
function toQueryString(query: JournalEntriesQuery): string {
  const queryParameters = new URLSearchParams()

  if (query.sort) queryParameters.set('sort', query.sort)
  if (query.type) queryParameters.set('type', query.type)
  if (query.order) queryParameters.set('order', query.order)
  if (query.search) queryParameters.set('search', query.search)
  if (query.status) queryParameters.set('status', query.status)
  if (query.dateReview) queryParameters.set('date_review', '1')
  if (query.amountReview) queryParameters.set('amount_review', '1')
  if (query.perPage) queryParameters.set('per_page', String(query.perPage))
  if (query.currentPage) queryParameters.set('page', String(query.currentPage))

  return queryParameters.toString()
}
