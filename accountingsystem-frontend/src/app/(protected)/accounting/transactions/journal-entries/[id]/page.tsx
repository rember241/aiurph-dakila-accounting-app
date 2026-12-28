import { notFound } from 'next/navigation'

import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import { zUuid } from '@/lib/schemas/uuid'
import { serverCan } from '@/lib/server-access'
import { AccessDeniedState } from '@/views/shared/AccessDeniedState'
import JournalEntryDetailPage from '@views/(protected)/accounting/transactions/journal-entries/JournalEntryDetailPage'

export default async function Page({ params }: { params: Promise<{ id: string }> }) {
  if (!(await serverCan(APP_ABILITIES.journalRead))) {
    return (
      <AccessDeniedState
        title='Journal entry is not available'
        description='Your current company role does not include permission to view journal entries.'
      />
    )
  }

  const { id } = await params

  if (!zUuid().safeParse(id).success) notFound()

  return <JournalEntryDetailPage id={id} />
}
