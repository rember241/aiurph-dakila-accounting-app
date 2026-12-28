'use client'

import FilterTabs from '@components/app/Accounting/FilterTabs'

import type { JournalEntryStatus } from '@/features/(protected)/accounting/transactions/journal-entries/model/journal-entries.types'

type Props = {
  value: JournalEntryStatus | ''
  setJournalStatus: (value: JournalEntryStatus | '') => void
  disabled?: boolean
}

const journalStatuses = [
  {
    label: 'All Statuses',
    icon: 'bx-list-ul',
    value: ''
  },
  {
    label: 'Posted',
    icon: 'bx-check-circle',
    value: 'posted'
  },
  {
    label: 'Draft',
    icon: 'bx-edit',
    value: 'draft'
  },
  {
    label: 'Void',
    icon: 'bx-block',
    value: 'void'
  }
] as const

function JournalEntryFilter({ value, setJournalStatus, disabled }: Props) {
  return (
    <FilterTabs
      label='Journal status'
      value={value}
      onChange={setJournalStatus}
      options={journalStatuses}
      disabled={disabled}
    />
  )
}

export default JournalEntryFilter
