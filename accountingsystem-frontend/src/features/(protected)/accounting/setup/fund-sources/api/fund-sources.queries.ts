import { useQuery, useQueryClient } from '@tanstack/react-query'

import { sameCompanyPage, useSetupReadCompanyId, useSetupMutation } from '../../setup-company'
import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import { accessDenied, retryAuthorizedRead, useLedgerFigures, useReportAccess } from '../../../reports/useReportAccess'
import { canExport } from '../../../reports/report-request'

import type {
  FundSourceActivityQuery,
  FundSourcesQuery
} from '@/features/(protected)/accounting/setup/fund-sources/model/fund-sources.types'
import {
  createFundSource,
  deleteFundSource,
  editFundSource,
  fetchFundSourceActivity,
  fetchFundSources
} from '@/features/(protected)/accounting/setup/fund-sources/api/fund-sources.api'

/**
 * Custom hook to fetch fund sources based on the
 * provided search/sort/pagination parameters
 *
 * @param {FundSourcesQuery} query The search/sort/pagination parameters
 */
export function useFundSourcesQuery(query: FundSourcesQuery) {
  const companyId = useSetupReadCompanyId([APP_ABILITIES.accountingRead, APP_ABILITIES.journalRead])

  return useQuery({
    queryKey: ['fund-sources', companyId, query],
    queryFn: ({ signal }) => fetchFundSources(query, companyId, signal),
    enabled: !!companyId,
    placeholderData: (data, previous) => sameCompanyPage(companyId, data, previous),
    staleTime: 10_000
  })
}

/**
 * Custom hook to fetch the posted activity of one fund source.
 *
 * @param fundSourceId The selected fund source, or null when no activity view is open
 * @param query Date range and pagination parameters
 */
export function useFundSourceActivityQuery(fundSourceId: string | null, query: FundSourceActivityQuery) {
  const client = useQueryClient()
  const access = useReportAccess(true)
  const { companyId, scope } = access
  const queryKey = ['fund-sources', companyId, 'activity', fundSourceId, query, scope] as const
  const enabled = !!scope && !!fundSourceId

  const activity = useQuery({
    queryKey,
    queryFn: ({ signal }) => fetchFundSourceActivity(fundSourceId as string, query, companyId, signal),
    enabled,
    retry: retryAuthorizedRead,
    structuralSharing: false,
    gcTime: 0
  })

  const denied = !scope || accessDenied(activity.error)
  const data = useLedgerFigures(activity, !enabled)

  function current() {
    const state = client.getQueryState(queryKey)

    return !!query.dateFrom && !!query.dateTo && !!data?.accounts && !!data.version && data.fundSource.id === fundSourceId &&
      data.period?.from === query.dateFrom && data.period.to === query.dateTo &&
      access.current() && canExport(state) && state?.data === data
  }

  return { ...activity, companyId, scope, checking: access.checking, denied, data, current }
}

/**
 * Custom hook to create a new fund source based on the given data
 */
export function useCreateFundSourceMutation() {
  return useSetupMutation('fund-sources', createFundSource)
}

/**
 * Custom hook to edit a fund source
 */
export function useEditFundSourceMutation() {
  return useSetupMutation('fund-sources', editFundSource)
}

/**
 * Custom hook to delete a fund source
 */
export function useDeleteFundSourceMutation() {
  return useSetupMutation('fund-sources', deleteFundSource)
}
