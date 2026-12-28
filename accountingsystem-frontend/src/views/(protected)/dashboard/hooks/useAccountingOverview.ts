'use client'

import { useQuery } from '@tanstack/react-query'
import { format, startOfMonth } from 'date-fns'

import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'
import { setupRequest } from '@/features/(protected)/accounting/setup/setup-company'
import { accessDenied, retryAuthorizedRead, useLedgerFigures, useReportAccess } from '@/features/(protected)/accounting/reports/useReportAccess'

export type DashboardMonth = {
  month: string
  totalIncome: string
  totalExpenses: string
  netProfit: string
  cashBalance: string | null
  receivables: string | null
  payables: string | null
}

export type RankedAccount = { id: string; name: string; amount: string }

type OverviewData = {
  months: DashboardMonth[]
  rankings: { totalIncome: RankedAccount[]; totalExpenses: RankedAccount[] }
}

export function useAccountingOverview() {
  const { companyId, scope, access, checking } = useReportAccess()
  const today = new Date()
  const date = format(today, 'yyyy-MM-dd')
  const startDate = format(startOfMonth(today), 'yyyy-MM-dd')

  const metrics = useQuery({
    queryKey: ['accountingDashboard', companyId, date, scope],
    queryFn: async ({ signal }) => {
      const { data } = await laravelBrowserClient.get<OverviewData>('/api/v1/accounting/dashboard', {
        ...setupRequest(companyId, signal),
        params: { startDate, date, summaryOnly: 1 }
      })

      return data
    },
    enabled: !!scope,
    retry: retryAuthorizedRead,
    gcTime: 0,
    staleTime: 30_000
  })

  const denied = !scope || accessDenied(metrics.error)
  const data = useLedgerFigures(metrics, denied)

  return { metrics: { ...metrics, data }, today, canAny: access.canAny, denied, checking }
}
