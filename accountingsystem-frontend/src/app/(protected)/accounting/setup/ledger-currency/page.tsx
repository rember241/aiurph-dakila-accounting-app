import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import { serverCan } from '@/lib/server-access'
import LedgerCurrencyPage from '@views/(protected)/accounting/setup/ledger-currency/LedgerCurrencyPage'
import { AccessDeniedState } from '@/views/shared/AccessDeniedState'

export default async function Page() {
  if (!(await serverCan(APP_ABILITIES.accountingRead))) {
    return (
      <AccessDeniedState
        title='Ledger currency unavailable'
        description='Your company role needs accounting read access to view ledger currency setup.'
      />
    )
  }

  return <LedgerCurrencyPage />
}
