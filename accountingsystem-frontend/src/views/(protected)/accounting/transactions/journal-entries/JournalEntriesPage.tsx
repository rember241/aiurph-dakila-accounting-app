'use client'

import { useState } from 'react'

import Link from 'next/link'
import { useRouter } from 'next/navigation'

import { Alert, Button, Checkbox, FormControlLabel, Typography } from '@mui/material'
import { ToastContainer } from 'react-toastify'

import CustomPageHeader from '@components/app/CustomPageHeader'
import { LedgerUnits } from '@components/app/Accounting/LedgerUnits'
import FilterPromptCard from '@components/app/Accounting/FilterPromptCard'
import StatusFilters from '@components/app/StatusFilters'
import ServerRegister, { useRegisterOrder } from '@components/app/ServerRegister'
import { useMeQuery } from '@/features/auth/api/auth.queries'
import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import { useJournalEntriesQuery } from '@/features/(protected)/accounting/transactions/journal-entries/api/journal-entries.queries'
import type {
  JournalEntryColumn,
  JournalEntryStatus,
  JournalEntryType,
  JournalSort
} from '@/features/(protected)/accounting/transactions/journal-entries/model/journal-entries.types'
import { useDebouncedValue } from '@/hooks/useDebouncedValue'
import { journalPermissions } from './components/JournalEditor'
import { journalActions, getJournalColumns } from './components/JournalEntryColumns'
import JournalEntryFilter from './components/JournalEntryFilter'
import JournalEntryViewModal from './components/JournalEntryViewModal'

const journalTypes = [
  { value: '', label: 'All Entries', icon: 'bx-list-ul' },
  { value: 'general', label: 'General', icon: 'bx-book' },
  { value: 'adjusting', label: 'Adjusting', icon: 'bx-adjust' },
  { value: 'closing', label: 'Closing', icon: 'bx-lock-alt' }
] as const

const register = '/accounting/transactions/journal-entries'

export default function JournalEntriesPage() {
  const access = useCurrentTenantAccess()
  const me = useMeQuery()
  const actor = me.data?.user

  if (me.isLoading || access.isLoading) return <Typography role='status'>Checking journal access…</Typography>

  if (!actor?.id || !access.tenantId || actor.company?.id !== access.tenantId || !me.isSuccess || me.isPaused) {
    return (
      <Alert severity='error' action={<Button onClick={() => void me.refetch()}>Retry</Button>}>
        Could not verify your company and sign-in.
      </Alert>
    )
  }

  if (!access.can(APP_ABILITIES.journalRead)) {
    return <Alert severity='info'>Your current role does not include journal access.</Alert>
  }

  return <JournalRegister key={`${actor.id}:${access.tenantId}`} />
}

function JournalRegister() {
  const router = useRouter()
  const rights = journalPermissions(useCurrentTenantAccess().can)
  const [selection, select] = useState<{ entry: JournalEntryColumn; mode: 'view' | 'void' }>()
  const [text, setText] = useState('')
  const search = useDebouncedValue(text.trim(), 350)
  const [type, setType] = useState<JournalEntryType | ''>('')
  const [status, setStatus] = useState<JournalEntryStatus | ''>('')
  const [dateReview, setDateReview] = useState(false)
  const [amountReview, setAmountReview] = useState(false)
  const { order, change } = useRegisterOrder<JournalSort>('date')
  const filtered = !!(text.trim() || type || status || dateReview || amountReview)
  const searching = text.trim() !== search

  const entries = useJournalEntriesQuery({
    search,
    type,
    status,
    dateReview,
    amountReview,
    currentPage: order.page,
    perPage: order.perPage,
    sort: order.sortField,
    order: order.sortDir
  })

  const result = entries.isSuccess && !searching && !entries.isPlaceholderData ? entries.data : undefined

  function view(entry: JournalEntryColumn) {
    select({ entry, mode: 'view' })
  }

  function clearFilters() {
    setText('')
    setType('')
    setStatus('')
    setDateReview(false)
    setAmountReview(false)
    change({ page: 1 })
  }

  return (
    <>
      <ToastContainer stacked autoClose={3500} position='top-center' />
      <CustomPageHeader title='Journal Entries' description={<LedgerUnits />}>
        {rights.create && (
          <Button variant='contained' component={Link} href={`${register}/new`} startIcon={<i className='bx-plus' />}>
            New Entry
          </Button>
        )}
      </CustomPageHeader>
      <StatusFilters
        mb={4}
        label='Journal entry type'
        value={type}
        options={journalTypes}
        onChange={value => {
          change({ page: 1 })
          setType(value)
        }}
        search={{
          label: 'Search journal entries',
          placeholder: 'Journal number, reference, or note',
          value: text,
          onChange: value => {
            change({ page: 1 })
            setText(value)
          }
        }}
        onReset={filtered ? clearFilters : undefined}
      >
        <JournalEntryFilter
          value={status}
          setJournalStatus={value => {
            change({ page: 1 })
            setStatus(value)
          }}
        />
        <FormControlLabel
          label='Needs date review'
          sx={{ mx: 0 }}
          control={
            <Checkbox
              checked={dateReview}
              onChange={event => {
                change({ page: 1 })
                setDateReview(event.target.checked)
              }}
            />
          }
        />
        <FormControlLabel
          label='Needs amount review'
          sx={{ mx: 0 }}
          control={
            <Checkbox
              checked={amountReview}
              onChange={event => {
                change({ page: 1 })
                setAmountReview(event.target.checked)
              }}
            />
          }
        />
      </StatusFilters>
      <ServerRegister
        title='journal entries'
        data={result ? { items: result.data, total: result.meta.total } : undefined}
        failed={!searching && (entries.isError || entries.isPaused)}
        retry={() => void entries.refetch()}
        busy={searching || entries.isFetching}
        order={order}
        change={change}
        columns={getJournalColumns(view)}
        actionWidth={rights.edit ? 160 : 84}
        actions={entry => journalActions(entry, {
          view,
          edit: rights.edit ? row => router.push(`${register}/${row.id}/edit`) : undefined,
          voidEntry: rights.edit ? row => select({ entry: row, mode: 'void' }) : undefined
        })}
        empty={
          filtered ? (
            <Alert severity='info'>No entries match these filters.</Alert>
          ) : (
            <FilterPromptCard
              mainText='No journal entries yet'
              subText={rights.create ? 'Select New Entry to record a transaction.' : 'Entries will appear here once recorded.'}
            />
          )
        }
      />
      {selection && (
        <JournalEntryViewModal
          {...selection}
          handleClose={refresh => {
            select(undefined)
            if (refresh) void entries.refetch()
          }}
        />
      )}
    </>
  )
}
