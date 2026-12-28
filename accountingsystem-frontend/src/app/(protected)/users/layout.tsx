import type { ReactNode } from 'react'

import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import { AccessDeniedState } from '@/views/shared/AccessDeniedState'
import { requireServerCurrentTenantId } from '@/lib/current-tenant'
import { serverCan } from '@/lib/server-access'

export default async function UsersLayout({ children }: { children: ReactNode }) {
  await requireServerCurrentTenantId()

  if (!(await serverCan(APP_ABILITIES.rolesRead))) {
    return (
      <AccessDeniedState
        title='Roles are not available'
        description='Your current company role does not include access to role administration.'
      />
    )
  }

  return children
}
