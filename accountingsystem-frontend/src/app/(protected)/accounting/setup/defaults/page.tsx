import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import { serverCan } from '@/lib/server-access'
import { AccountingDefaultsPage } from '@views/(protected)/accounting/setup/accounting-defaults/AccountingDefaultsPage'
import { AccessDeniedState } from '@/views/shared/AccessDeniedState'

export default async function Page() {
  if (!(await serverCan(APP_ABILITIES.accountingRead))) {
    return (
      <AccessDeniedState
        title='Accounting defaults are unavailable'
        description='Your company role needs accounting read access to view these accounts.'
      />
    )
  }

  return <AccountingDefaultsPage />
}
