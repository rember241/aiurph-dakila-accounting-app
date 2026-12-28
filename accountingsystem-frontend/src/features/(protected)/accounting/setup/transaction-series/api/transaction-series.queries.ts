import { useQuery } from '@tanstack/react-query'

import { sameCompanyPage, useSetupReadCompanyId, useSetupMutation } from '../../setup-company'
import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'

import type { JournalNumbersQuery } from '@/features/(protected)/accounting/setup/transaction-series/model/transaction-series.types'
import {
  createJournalNumber,
  deleteJournalNumber,
  editJournalNumber,
  fetchJournalNumbers
} from '@/features/(protected)/accounting/setup/transaction-series/api/transaction-series.api'

/**
 * Loads transaction-series records for the setup screen.
 */
export function useJournalNumbersQuery(query: JournalNumbersQuery) {
  const companyId = useSetupReadCompanyId([APP_ABILITIES.accountingRead, APP_ABILITIES.journalRead])

  return useQuery({
    queryKey: ['journalNumbers', companyId, query],
    queryFn: ({ signal }) => fetchJournalNumbers(query, companyId, signal),
    enabled: !!companyId,

    // Keep the previous page visible while the next query is loading so table
    // pagination and filtering feel stable.
    placeholderData: (data, previous) => sameCompanyPage(companyId, data, previous),
    staleTime: 10_000
  })
}

/**
 * Creates a transaction series and refreshes the cached list.
 */
export function useCreateJournalNumberMutation() {
  return useSetupMutation('journalNumbers', createJournalNumber)
}

/**
 * Updates a transaction series entry.
 */
export function useEditJournalNumberMutation() {
  return useSetupMutation('journalNumbers', editJournalNumber)
}

/**
 * Deletes a transaction series entry and refreshes the table.
 */
export function useDeleteJournalNumberMutation() {
  return useSetupMutation('journalNumbers', deleteJournalNumber)
}
