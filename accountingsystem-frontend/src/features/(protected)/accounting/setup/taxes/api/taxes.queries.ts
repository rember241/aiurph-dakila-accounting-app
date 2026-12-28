import { useQuery } from '@tanstack/react-query'

import { sameCompanyPage, useSetupReadCompanyId, useSetupMutation } from '../../setup-company'

import type { TaxesQuery } from '@/features/(protected)/accounting/setup/taxes/model/taxes.types'
import {
  createTax,
  deleteTax,
  editTax,
  fetchTaxes
} from '@/features/(protected)/accounting/setup/taxes/api/taxes.api'

/**
 * Custom hook to fetch taxes based on the
 * provided search/sort/pagination parameters
 *
 * @param {TaxesQuery} query The search/sort/pagination parameters
 */
export function useTaxesQuery(query: TaxesQuery) {
  const companyId = useSetupReadCompanyId()

  return useQuery({
    queryKey: ['taxes', companyId, query],
    queryFn: ({ signal }) => fetchTaxes(query, companyId, signal),
    enabled: !!companyId,
    placeholderData: (data, previous) => sameCompanyPage(companyId, data, previous),
    staleTime: 10_000
  })
}

/**
 * Custom hook to create a new tax based on the given data
 */
export function useCreateTaxMutation() {
  return useSetupMutation('taxes', createTax)
}

/**
 * Custom hook to edit a tax
 */
export function useEditTaxMutation() {
  return useSetupMutation('taxes', editTax)
}

/**
 * Custom hook to delete a tax
 */
export function useDeleteTaxMutation() {
  return useSetupMutation('taxes', deleteTax)
}
