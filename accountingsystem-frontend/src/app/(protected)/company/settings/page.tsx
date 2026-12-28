import AccountingWorkspace from '@components/app/Accounting/AccountingWorkspace'
import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import { requireServerCurrentTenantId } from '@/lib/current-tenant'
import { serverCan } from '@/lib/server-access'
import CompanySettingsPage from '@views/(protected)/company/CompanySettingsPage'
import { AccessDeniedState } from '@/views/shared/AccessDeniedState'

export default async function Page() {
  await requireServerCurrentTenantId()

  if (!(await serverCan(APP_ABILITIES.accountingRead))) {
    return (
      <AccessDeniedState
        title='Company Settings unavailable'
        description='Your company role needs accounting read access to view company details.'
      />
    )
  }

  return (
    <AccountingWorkspace>
      <CompanySettingsPage />
    </AccountingWorkspace>
  )
}
