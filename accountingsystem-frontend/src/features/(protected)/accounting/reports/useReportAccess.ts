import { useState } from 'react'

import { useQueryClient, type QueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'

import { AUTH_QUERY_KEYS, useMeQuery } from '@/features/auth/api/auth.queries'
import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import {
  APP_ABILITIES,
  hasAnyCurrentTenantAbility,
  type CurrentTenantAccessState
} from '@/features/auth/access/model/access.schema'
import type { MeResponse } from '@/features/auth/model/auth.schema'
import { browserSession } from '@/lib/axios/accounting-session'
import { canExport } from './report-request'
import { reportReviewGuidance, retryLedgerRead } from './report-date-review'

export const reportAccessGuidance = 'Unable to verify your access to these figures. Reload to check your company and permissions.'

export function accessDenied(error: unknown) {
  return isAxiosError(error) && (error.response?.status === 401 || error.response?.status === 403)
}

export function retryAuthorizedRead(failures: number, error: unknown) {
  return !accessDenied(error) && retryLedgerRead(failures, error)
}

// Re-read the cache at the point of use: query observers may not have rendered
// a revoked grant or a changed actor yet when a pending download completes.
export function ledgerScope(client: QueryClient, companyId: string, fund = false) {
  const me = client.getQueryState<MeResponse>(AUTH_QUERY_KEYS.me)
  const permissions = client.getQueryState<CurrentTenantAccessState>(['auth', 'tenant-access'])
  const user = me?.data?.user
  const access = permissions?.data?.data
  const session = browserSession()

  if (!canExport(me) || !canExport(permissions) || !companyId || !user || user.company?.id !== companyId ||
    !Number.isSafeInteger(user.id) || user.id < 1 || access?.tenantId !== companyId) return

  if (session && (session.blocked || session.client !== client || session.actorId !== user.id ||
    session.companyId !== companyId)) return

  const abilities = fund ? [APP_ABILITIES.accountingRead, APP_ABILITIES.journalRead] : [APP_ABILITIES.accountingRead]

  if (hasAnyCurrentTenantAbility(access, abilities)) return `${companyId}:${user.id}`
}

export function useReportAccess(fund = false) {
  const client = useQueryClient()
  const me = useMeQuery()
  const access = useCurrentTenantAccess()
  const companyId = me.data?.user?.company?.id ?? ''
  const checking = me.isLoading || me.isFetching || access.isLoading || access.isFetching
  const scope = checking || !me.isSuccess ? undefined : ledgerScope(client, companyId, fund)

  return {
    companyId, scope, checking, access, company: me.data?.user?.company,
    current: () => !!scope && (typeof window === 'undefined' || !!browserSession()) &&
      ledgerScope(client, companyId, fund) === scope
  }
}

// Changing filters can select an older, successful cache entry. Keep the
// guidance until a successful read supersedes the failure, even after a reset.
export function useLedgerReview(
  query: { error: unknown; errorUpdatedAt: number; isSuccess: boolean; dataUpdatedAt: number },
  exportFailure?: { message: string; at: number }
) {
  const [hold, setHold] = useState<{ message: string; at: number }>()
  const message = reportReviewGuidance(query.error)
  const failure = message ? { message, at: query.errorUpdatedAt } : exportFailure

  if (failure && (!hold || failure.at > hold.at || (failure.at === hold.at && failure.message !== hold.message))) {
    setHold(failure)
  }

  if (!failure && hold && query.isSuccess && query.dataUpdatedAt > hold.at) {
    setHold(undefined)

    return undefined
  }

  return failure?.message ?? hold?.message
}

// A later transport failure must not bring back a snapshot previously withheld
// on a permission or ledger error. Only a fresh success can release that hold.
export function useLedgerFigures<T>(query: { data?: T; isSuccess: boolean; error: unknown }, blocked: boolean) {
  const [withheld, setWithheld] = useState<T>()
  const hide = blocked || accessDenied(query.error) || !!reportReviewGuidance(query.error)

  if (hide && query.data !== withheld) setWithheld(query.data)
  if (!hide && query.isSuccess && withheld !== undefined) setWithheld(undefined)

  return hide || (!query.isSuccess && withheld === query.data) ? undefined : query.data
}
