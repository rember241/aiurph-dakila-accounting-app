import { useMutation, useQueryClient } from '@tanstack/react-query'

import { useMeQuery } from '@/features/auth/api/auth.queries'
import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { FinancialCommands, type FinancialRequest } from './financial-command'
import { invalidateAccountingPostings } from './invalidate-postings'

const commands = new FinancialCommands()

export function useFinancialMutation<Input, Result>(
  operation: string,
  write: (input: Input, request: FinancialRequest) => Promise<Result>,
  onSuccess?: (result: Result, input: Input, companyId: string) => void
) {
  const me = useMeQuery()
  const access = useCurrentTenantAccess()
  const actor = me.isSuccess ? me.data.user : null
  const companyId = actor?.company?.id === access.tenantId ? access.tenantId : ''
  const actorId = actor?.id ?? 0
  const client = useQueryClient()

  return useMutation({
    mutationKey: ['financial-command', companyId, actorId, operation],

    // React Query's default offline mode can queue an initial submission for reconnect.
    networkMode: 'always',
    retry: false,
    mutationFn: (input: Input) =>
      commands.run({ companyId, actorId, operation }, input, request => write(input, request)),
    onSuccess: (result, input) => {
      onSuccess?.(result, input, companyId)
      void invalidateAccountingPostings(client, companyId)
    }
  })
}
