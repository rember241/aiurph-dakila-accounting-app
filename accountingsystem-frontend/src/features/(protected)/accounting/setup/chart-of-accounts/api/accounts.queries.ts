import { useQuery } from '@tanstack/react-query'

import { sameCompanyPage, useSetupReadCompanyId, useSetupMutation } from '../../setup-company'
import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'

import {
  fetchAccounts,
  fetchAccountsTree,
  type AccountsQuery,
  createAccount,
  updateAccount,
  deleteAccount,
  fetchAccountStats,
  fetchAccountTypesByCoreType,
  fetchDetailTypesByAccountType
} from './accounts.api'

import type {
  AccountStatsResponse,
  AccountUpsertPayload
} from '@/features/(protected)/accounting/setup/chart-of-accounts/model/accounts.types'

export function useAccountsQuery(query: AccountsQuery, enabled = true) {
  const companyId = useSetupReadCompanyId()

  return useQuery({
    queryKey: ['accounts', companyId, query],
    queryFn: ({ signal }) => fetchAccounts(query, companyId, signal),
    enabled: enabled && !!companyId,
    placeholderData: (data, previous) => sameCompanyPage(companyId, data, previous),
    staleTime: 10_000
  })
}

export function useAccountsTreeQuery(
  query: Omit<AccountsQuery, 'page' | 'pageSize' | 'sortField' | 'sortDir'> = {},
  options?: { enabled?: boolean }
) {
  const companyId = useSetupReadCompanyId()

  return useQuery({
    queryKey: ['accounts', companyId, 'tree', query],
    queryFn: ({ signal }) => fetchAccountsTree(query, companyId, signal),
    enabled: !!companyId && (options?.enabled ?? true),
    staleTime: 10_000
  })
}

export function useCreateAccountMutation() {
  return useSetupMutation('accounts', createAccount)
}

export function useUpdateAccountMutation() {
  return useSetupMutation('accounts', ({ id, payload }: { id: string; payload: AccountUpsertPayload }, companyId) =>
    updateAccount(id, payload, companyId)
  )
}

export function useDeleteAccountMutation() {
  return useSetupMutation('accounts', deleteAccount)
}

export function useAccountStatsQuery() {
  const companyId = useSetupReadCompanyId([APP_ABILITIES.accountingRead])

  return useQuery<AccountStatsResponse>({
    queryKey: ['accounts', companyId, 'stats'],
    queryFn: ({ signal }) => fetchAccountStats(companyId, signal),
    enabled: !!companyId
  })
}

export function useAccountTypesByCoreTypeQuery(coreType?: string) {
  const companyId = useSetupReadCompanyId([APP_ABILITIES.accountingRead])

  return useQuery({
    queryKey: ['accounts', companyId, 'account-types', coreType],
    queryFn: ({ signal }) => fetchAccountTypesByCoreType(coreType!, companyId, signal),
    enabled: !!companyId && !!coreType
  })
}

export function useDetailTypesByAccountTypeQuery(accountTypeId?: number) {
  const companyId = useSetupReadCompanyId([APP_ABILITIES.accountingRead])

  return useQuery({
    queryKey: ['accounts', companyId, 'detail-types', accountTypeId],
    queryFn: ({ signal }) => fetchDetailTypesByAccountType(accountTypeId as number, companyId, signal),
    enabled: !!companyId && Number.isInteger(accountTypeId) && (accountTypeId as number) > 0
  })
}
