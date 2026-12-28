import { useRef, useState } from 'react'

import { Alert, Button, Dialog, DialogActions, DialogContent, DialogTitle, Stack, Typography } from '@mui/material'
import { isAxiosError } from 'axios'
import { toast } from 'react-toastify'

import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import type { JournalEntryColumn } from '@/features/(protected)/accounting/transactions/journal-entries/model/journal-entries.types'
import {
  usePostJournalEntryMutation,
  useVoidJournalEntryMutation
} from '@/features/(protected)/accounting/transactions/journal-entries/api/journal-entries.queries'
import { journalError, journalPermissions } from './JournalEditor'
import { allowsManualActions, journalNumber } from './JournalEntryColumns'
import { journalTotals } from '@/features/(protected)/accounting/transactions/journal-entries/model/journal-balance'
import JournalEntryLines from './JournalEntryLines'

type Props = {
  entry: JournalEntryColumn
  mode: 'view' | 'void'
  handleClose: (refresh: boolean) => void
}

export default function JournalEntryViewModal({ entry, mode, handleClose }: Props) {
  const rights = journalPermissions(useCurrentTenantAccess().can)
  const [confirming, setConfirming] = useState(false)
  const writing = useRef(false)
  const post = usePostJournalEntryMutation()
  const voidEntry = useVoidJournalEntryMutation()
  const manual = rights.edit && allowsManualActions(entry)
  const voiding = mode === 'void' && manual
  const command = voiding ? voidEntry : post
  const stale = isAxiosError(command.error) && [404, 409].includes(command.error.response?.status ?? 0)
  const canPost = manual && entry.status === 'draft' && entry.journalItems.length >= 2 && journalTotals(entry)?.matchesHeader
  const number = journalNumber(entry)

  function confirm() {
    if (writing.current || stale || !manual || (!voiding && (!confirming || !canPost))) return
    writing.current = true
    command.mutate({ id: entry.id, version: entry.version }, {
      onSuccess: () => {
        toast.success(`Journal ${number} ${voiding ? 'voided' : 'posted'}.`)
        handleClose(false)
      },
      onError: () => {
        writing.current = false
      }
    })
  }

  function close() {
    if (!writing.current) handleClose(command.isError)
  }

  function cancelPost() {
    if (writing.current) return
    if (stale) return close()
    setConfirming(false)
  }

  const error = command.isError && <Alert severity='error'>{journalError(command.error)}</Alert>

  return (
    <>
      <Dialog fullWidth maxWidth='lg' open onClose={close}>
        <DialogTitle>{voiding ? `Void journal ${number}?` : `Journal Entry #${number}`}</DialogTitle>
        <DialogContent>
          <Stack spacing={3} sx={{ overflowWrap: 'anywhere' }}>
            {entry.sourceLinked && <Alert severity='info'>Make corrections through the original transaction.</Alert>}
            {entry.dateReviewRequired && <Alert severity='warning'>Review the original journal date before making changes.</Alert>}
            {voiding && (
              <Alert severity='warning'>
                {entry.status === 'posted'
                  ? `Voiding changes balances and regenerated reports from ${entry.date} onward. For a correction on a later date, post a separate adjusting journal instead.`
                  : 'This draft can no longer be posted.'}
                {' '}The entry remains on file and cannot be reactivated.
              </Alert>
            )}
            <Typography>{entry.date ?? 'Unknown date'} · {entry.type.toUpperCase()} · {entry.status.toUpperCase()}</Typography>
            <Typography>Fund source: {entry.fundSource || '—'}</Typography>
            <Typography>Reference number: {entry.referenceNumber || '—'}</Typography>
            {entry.note && <Typography sx={{ whiteSpace: 'pre-wrap' }}>{entry.note}</Typography>}
            <JournalEntryLines entry={entry} />
            {!confirming && error}
          </Stack>
        </DialogContent>
        <DialogActions>
          <Button onClick={close} disabled={command.isPending} variant='outlined'>
            {stale ? 'Close and refresh' : voiding ? 'Cancel' : 'Close'}
          </Button>
          {voiding && (
            <Button color='error' variant='contained' disabled={stale || command.isPending} onClick={confirm}>
              {command.isPending ? 'Voiding…' : 'Void'}
            </Button>
          )}
          {!voiding && canPost && (
            <Button variant='contained' disabled={stale || command.isPending} onClick={() => setConfirming(true)}>
              Post
            </Button>
          )}
        </DialogActions>
      </Dialog>
      {!voiding && canPost && (
        <Dialog open={confirming} onClose={cancelPost}>
          <DialogTitle>Post journal entry #{number}?</DialogTitle>
          <DialogContent>
            <Typography>Posting updates ledger balances and financial reports. You can no longer edit this entry.</Typography>
            {error}
          </DialogContent>
          <DialogActions>
            <Button onClick={cancelPost} disabled={post.isPending} color='secondary' variant='outlined'>
              {stale ? 'Close and refresh' : 'Cancel'}
            </Button>
            <Button variant='contained' disabled={stale || post.isPending} onClick={confirm}>
              {post.isPending ? 'Posting…' : 'Confirm posting'}
            </Button>
          </DialogActions>
        </Dialog>
      )}
    </>
  )
}
