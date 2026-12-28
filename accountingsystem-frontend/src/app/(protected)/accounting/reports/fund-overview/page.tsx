import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import { serverCan } from '@/lib/server-access'
import { AccessDeniedState } from '@/views/shared/AccessDeniedState'
import FundOverviewPage from '@views/(protected)/accounting/reports/fund-overview/FundOverviewPage'

export default async function Page() {
  if (!(await serverCan(APP_ABILITIES.accountingRead))) {
    return (
      <AccessDeniedState
        title='Fund Overview is not available'
        description='Your current company role does not include permission to view accounting reports.'
      />
    )
  }

  return <FundOverviewPage />
}
