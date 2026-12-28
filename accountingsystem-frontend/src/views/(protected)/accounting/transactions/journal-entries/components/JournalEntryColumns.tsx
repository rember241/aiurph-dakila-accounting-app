import { Chip, Stack, Typography } from '@mui/material'

import RegisterRecordLink from '@components/app/RegisterRecordLink'
import type { RegisterAction, RegisterColumn } from '@components/app/ServerRegister'
import type {
  JournalEntryColumn,
  JournalSort
} from '@/features/(protected)/accounting/transactions/journal-entries/model/journal-entries.types'
import { currencyFormatter } from '@/utils/journal-entries/currencyFormatter'

export function journalNumber(entry: JournalEntryColumn) {
  return `${entry.prefix}-${String(entry.journalNumber).padStart(4, '0')}`
}

type Handler = (entry: JournalEntryColumn) => void

export const getJournalColumns = (view: Handler): RegisterColumn<JournalEntryColumn, JournalSort>[] => [
  { label: 'Date', sort: 'date', width: 116, render: row => row.date ?? 'Unknown · Review date' },
  {
    label: 'Journal #',
    sort: 'journalNumber',
    width: 146,
    render: (row, tabIndex: 0 | -1 = 0) => (
      <RegisterRecordLink
        action='View journal'
        label={journalNumber(row)}
        caption={row.type}
        summary={row.sourceLinked ? 'Source linked' : undefined}
        tabIndex={tabIndex}
        onOpen={() => view(row)}
      />
    )
  },
  {
    label: 'Reference / note',
    sort: 'referenceNumber',
    render: row => (
      <Stack>
        <Typography>{row.referenceNumber || '—'}</Typography>
        {row.note && <Typography variant='body2'>{row.note}</Typography>}
      </Stack>
    )
  },
  { label: 'Fund source', render: row => row.fundSource },
  {
    label: 'Status',
    sort: 'status',
    width: 110,
    render: row => (
      <Chip
        size='small'
        variant='tonal'
        color={row.status === 'posted' ? 'success' : row.status === 'void' ? 'error' : 'secondary'}
        label={row.status.toUpperCase()}
      />
    )
  },
  {
    label: 'Amount',
    sort: 'amount',
    width: 184,
    numeric: true,
    render: row => {
      const amount = row.amount === null ? 'Unavailable' : currencyFormatter.format(row.amount)

      return row.amountReviewRequired ? (
        <Stack alignItems='end'>
          {amount}
          <Typography variant='caption' color='text.primary' fontWeight={600}>Amount needs review</Typography>
        </Stack>
      ) : amount
    }
  }
]

export function allowsManualActions(entry: JournalEntryColumn) {
  return (
    !!entry.date &&
    !entry.dateReviewRequired &&
    !entry.amountReviewRequired &&
    !entry.sourceLinked &&
    (entry.status === 'draft' || entry.status === 'posted')
  )
}

export function journalActions(
  entry: JournalEntryColumn,
  { view, edit, voidEntry }: { view: Handler; edit?: Handler; voidEntry?: Handler }
): RegisterAction[] {
  const label = `journal ${journalNumber(entry)}`
  const actions: RegisterAction[] = [{ label: `View ${label}`, icon: 'show', onClick: () => view(entry) }]

  if (!allowsManualActions(entry)) return actions

  if (edit && entry.status === 'draft') {
    actions.push({ label: `Edit ${label}`, icon: 'pencil', onClick: () => edit(entry) })
  }

  if (voidEntry) {
    actions.push({ label: `Void ${label}`, icon: 'block', color: 'error', onClick: () => voidEntry(entry) })
  }

  return actions
}
