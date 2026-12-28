import {
  useCreateFiscalYearMutation,
  useDeleteFiscalYearMutation,
  useSetCurrentFiscalYearMutation,
  useUpdateFiscalYearMutation,
  useTransitionPeriodStatusMutation
} from '@/features/(protected)/accounting/setup/period-management/api/period-management.queries'

export function useAccountingPeriodController() {
  const createYear = useCreateFiscalYearMutation()
  const setCurrentYear = useSetCurrentFiscalYearMutation()
  const setPeriodStatus = useTransitionPeriodStatusMutation()
  const updateFiscalYear = useUpdateFiscalYearMutation()
  const deleteFiscalYear = useDeleteFiscalYearMutation()

  return { createYear, setCurrentYear, setPeriodStatus, updateFiscalYear, deleteFiscalYear }
}
