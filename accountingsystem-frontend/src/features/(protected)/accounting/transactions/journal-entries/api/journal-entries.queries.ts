import { skipToken, useQuery } from '@tanstack/react-query'

import { useFinancialMutation } from '@/features/(protected)/accounting/shared/useFinancialMutation'
import { useSetupReadCompanyId } from '@/features/(protected)/accounting/setup/setup-company'
import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import type { JournalEntriesQuery } from '@/features/(protected)/accounting/transactions/journal-entries/model/journal-entries.types'
import {
  createJournalEntry,
  editJournalEntry,
  fetchJournalEntries,
  fetchEntryForEdit,
  postJournalEntry,
  voidJournalEntry
} from '@/features/(protected)/accounting/transactions/journal-entries/api/journal-entries.api'

/**
 * Custom hook to fetch journal entries based on
 * provided search/sort/filter/pagination parameters
 *
 * @param {JournalEntriesQuery} query The search/sort/filter/pagination parameters
 */
export function useJournalEntriesQuery(query: JournalEntriesQuery) {
  const companyId = useSetupReadCompanyId([APP_ABILITIES.journalRead])

  return useQuery({
    queryKey: ['journalEntries', companyId, 'list', query],
    queryFn: companyId ? ({ signal }) => fetchJournalEntries(query, companyId, signal) : skipToken,
    placeholderData: () => undefined,
    retry: false,
    staleTime: 10_000
  })
}

/**
 * Custom hook to fetch a single journal entry for editing
 *
 * @param {string} journalEntryId - The ID of the journal entry to be retrieved
 */
export function useEditJournalEntryQuery(journalEntryId: string) {
  const companyId = useSetupReadCompanyId([APP_ABILITIES.journalRead])

  return useQuery({
    queryKey: ['journalEntries', companyId, 'edit', journalEntryId],
    queryFn: companyId && journalEntryId ? ({ signal }) => fetchEntryForEdit(journalEntryId, companyId, signal) : skipToken,
    placeholderData: () => undefined,
    retry: false
  })
}

export function useCreateJournalEntryMutation() {
  return useFinancialMutation('journal.create', createJournalEntry)
}

export function useEditJournalEntryMutation() {
  return useFinancialMutation('journal.update', editJournalEntry)
}

export function usePostJournalEntryMutation() {
  return useFinancialMutation('journal.post', postJournalEntry)
}

export function useVoidJournalEntryMutation() {
  return useFinancialMutation('journal.void', voidJournalEntry)
}
