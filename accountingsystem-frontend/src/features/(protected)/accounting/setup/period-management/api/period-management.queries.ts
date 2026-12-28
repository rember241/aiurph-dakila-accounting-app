import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import { useSetupReadCompanyId } from '../../setup-company'
import * as api from './period-management.api'
import type {
  AccountingPeriodsQuery,
  FiscalYearsQuery,
  TransitionPeriodStatusPayload,
  UpdateFiscalYearPayload
} from '../models/period-management.types'

function usePeriodScope() {
  const companyId = useSetupReadCompanyId([APP_ABILITIES.periodRead])

  return {
    companyId,
    key: ['period-management', companyId],
    enabled: Boolean(companyId),
    staleTime: 10000,
    retry: false
  }
}

export function useFiscalYearsQuery(query: FiscalYearsQuery, enabled = true) {
  const scope = usePeriodScope()

  return useQuery({
    ...scope,
    queryKey: [...scope.key, 'fiscal-years', query],
    queryFn: ({ signal }) => api.fetchFiscalYears(query, scope.companyId, signal),
    enabled: scope.enabled && enabled
  })
}

export function useGetCurrentFiscalYearQuery() {
  const scope = usePeriodScope()

  return useQuery({
    ...scope,
    queryKey: [...scope.key, 'fiscal-years', 'current'],
    queryFn: ({ signal }) => api.getCurrentFiscalYear(scope.companyId, signal)
  })
}

export function usePeriodManagementKpiQuery() {
  const scope = usePeriodScope()

  return useQuery({
    ...scope,
    queryKey: [...scope.key, 'kpi'],
    queryFn: ({ signal }) => api.fetchPeriodManagementKpi(scope.companyId, signal)
  })
}

export function useAccountingPeriodsQuery<T>(query: AccountingPeriodsQuery, options?: { enabled?: boolean }) {
  const scope = usePeriodScope()

  return useQuery({
    ...scope,
    queryKey: [...scope.key, 'periods', query],
    queryFn: ({ signal }) => api.fetchAccountingPeriods(query, scope.companyId, signal),
    enabled: scope.enabled && (options?.enabled ?? true),
    select: response => response as T
  })
}

function useCalendarMutation<T, R>(mutationFn: (input: T, companyId: string) => Promise<R>) {
  const qc = useQueryClient()
  const { key, companyId } = usePeriodScope()

  return useMutation({
    mutationKey: key,
    networkMode: 'always',
    mutationFn: (input: T) => mutationFn(input, companyId),
    retry: false,
    onSuccess: () => qc.invalidateQueries({ queryKey: key })
  })
}

export function useCreateFiscalYearMutation() {
  return useCalendarMutation(api.createFiscalYear)
}

export function useSetCurrentFiscalYearMutation() {
  return useCalendarMutation(api.setCurrentFiscalYear)
}

export function useDeleteFiscalYearMutation() {
  return useCalendarMutation(api.deleteFiscalYear)
}

export function useUpdateFiscalYearMutation() {
  return useCalendarMutation(({ id, payload }: { id: string; payload: UpdateFiscalYearPayload }, companyId) =>
    api.updateFiscalYear(id, payload, companyId)
  )
}

export function useTransitionPeriodStatusMutation() {
  return useCalendarMutation(({ id, payload }: { id: string; payload: TransitionPeriodStatusPayload }, companyId) =>
    api.transitionAccountingPeriodStatus(id, payload, companyId)
  )
}
