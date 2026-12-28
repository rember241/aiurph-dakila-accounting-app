'use client'

import { useState } from 'react'

import { Alert } from '@mui/material'
import dayjs from 'dayjs'

import CustomPageHeader from '@components/app/CustomPageHeader'
import {
  useEditJournalEntryMutation,
  useEditJournalEntryQuery
} from '@/features/(protected)/accounting/transactions/journal-entries/api/journal-entries.queries'
import type { EditEntrySubmitValues, JournalDraft } from '@/features/(protected)/accounting/transactions/journal-entries/model/journal-entries.types'
import {
  JournalEditorScope,
  sameDraft,
  useEditorLookup,
  useJournalSave,
  useJournalSetup,
  validDraft
} from '../components/JournalEditor'
import EditJournalEntryForm from './components/EditJournalEntryForm'

export default function EditJournalEntryPage({ journalEntryId }: { journalEntryId: string }) {
  return (
    <JournalEditorScope id={journalEntryId}>
      <EditEntry id={journalEntryId} />
    </JournalEditorScope>
  )
}

function EditEntry({ id }: { id: string }) {
  const setup = useJournalSetup()
  const query = useEditJournalEntryQuery(id)

  const draft = useEditorLookup('the manual draft (check its status and source transaction)', query, data =>
    validDraft(data, id)
  )

  return (
    <>
      <CustomPageHeader title='Edit Journal Entry' description='Modify the details of this entry' />
      {setup.notice}
      {draft.notice}
      {draft.data && setup.funds && setup.accounts && setup.taxes && (
        <DraftEditor
          id={id}
          current={draft.data}
          blocked={draft.blocked || setup.blocked}
          refetch={query.refetch}
          accounts={setup.accounts}
          taxes={setup.taxes}
          fundSources={setup.funds}
        />
      )}
    </>
  )
}

type DraftProps = Pick<React.ComponentProps<typeof EditJournalEntryForm>, 'accounts' | 'taxes' | 'fundSources'> & {
  id: string
  current: JournalDraft
  blocked: boolean
  refetch: ReturnType<typeof useEditJournalEntryQuery>['refetch']
}

function DraftEditor({ id, current, blocked, refetch, ...options }: DraftProps) {
  const [original] = useState(current)
  const stale = !sameDraft(original, current)
  const update = useEditJournalEntryMutation()

  const save = useJournalSave(
    (data: EditEntrySubmitValues) => update.mutateAsync({ id, data, version: original.version }),
    async () => {
      if (!navigator.onLine) throw new Error('Reconnect to verify the draft before saving.')
      const latest = await refetch()

      if (!latest.isSuccess || latest.fetchStatus !== 'idle') {
        throw new Error('Nothing was submitted. Retry loading the draft to verify that it is still editable.')
      }

      if (!sameDraft(original, latest.data)) {
        throw new Error('This draft changed. Copy your edits and reopen the current draft before saving.')
      }
    }
  )

  return (
    <>
      {stale && (
        <Alert severity='warning'>
          This draft changed elsewhere. Copy your edits and reopen the draft before saving.
        </Alert>
      )}
      <EditJournalEntryForm
        {...options}
        defaultValues={{ ...original, date: dayjs(original.date) }}
        isSuccess={update.isSuccess}
        onSubmit={save.submit}
        onClose={save.close}
        isSubmitting={save.busy}
        blocked={blocked || stale}
        error={save.error}
      />
    </>
  )
}
