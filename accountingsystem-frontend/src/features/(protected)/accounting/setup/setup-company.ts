import { useMutation, useQueryClient } from '@tanstack/react-query'

import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { APP_ABILITIES, type AppAbility } from '@/features/auth/access/model/access.schema'
import { useMeQuery } from '@/features/auth/api/auth.queries'

export { companyRequest as setupRequest } from '@/lib/axios/company-request'

export function useSetupCompanyId() {
  const me = useMeQuery()

  return me.isSuccess ? (me.data.user?.company?.id ?? '') : ''
}

// The journal editor may read account and tax options without setup write access.
export function useSetupReadCompanyId(
  abilities: readonly AppAbility[] = [APP_ABILITIES.accountingRead, APP_ABILITIES.journalRead]
) {
  const companyId = useSetupCompanyId()
  const { tenantId, isLoading, canAny } = useCurrentTenantAccess()

  return !isLoading && companyId === tenantId && canAny(abilities) ? companyId : ''
}

export function sameCompanyPage<T>(companyId: string, data: T, previous?: { queryKey: readonly unknown[] }) {
  return companyId && previous?.queryKey[1] === companyId ? data : undefined
}

export function useSetupMutation<T, R>(
  resource: 'accounts' | 'taxes' | 'fund-sources' | 'journalNumbers',
  write: (variables: T, companyId: string) => Promise<R>
) {
  const companyId = useSetupCompanyId()
  const client = useQueryClient()
  const key = [resource, companyId] as const

  return useMutation({
    mutationKey: key,
    networkMode: 'always',
    mutationFn: (variables: T) => write(variables, companyId),
    retry: false,
    onSuccess: () => client.invalidateQueries({ queryKey: key })
  })
}
