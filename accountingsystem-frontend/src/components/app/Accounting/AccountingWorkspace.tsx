import type { ReactNode } from 'react'

import { getServerSession } from '@/lib/server-session'
import { AccessDeniedState } from '@/views/shared/AccessDeniedState'
import AccountingBoundary from './AccountingBoundary'

export default async function AccountingWorkspace({ children }: { children: ReactNode }) {
  const session = await getServerSession()
  const companyId = session?.user.company?.id

  if (!session || !companyId) {
    return <AccessDeniedState title='Accounting unavailable' description='Sign in to your company before continuing.' />
  }

  return (
    <AccountingBoundary identity={{ actorId: session.user.id, companyId }}>
      {children}
    </AccountingBoundary>
  )
}
