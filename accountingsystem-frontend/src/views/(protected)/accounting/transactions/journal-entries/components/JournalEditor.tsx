import type { ReactNode } from 'react'
import { Fragment, useEffect, useMemo, useRef, useState } from 'react'

import { useRouter } from 'next/navigation'

import { Alert, Button } from '@mui/material'
import { hashKey } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import dayjs from 'dayjs'

import { useMeQuery } from '@/features/auth/api/auth.queries'
import { useCurrentTenantAccessQuery } from '@/features/auth/access/api/current-tenant-access.queries'
import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import { UnconfirmedWrite } from '@/features/(protected)/accounting/shared/financial-command'
import { useAccountsTreeQuery } from '@/features/(protected)/accounting/setup/chart-of-accounts/api/accounts.queries'
import { useFundSourcesQuery } from '@/features/(protected)/accounting/setup/fund-sources/api/fund-sources.queries'
import { useTaxesQuery } from '@/features/(protected)/accounting/setup/taxes/api/taxes.queries'
import { extractLaravelErrorMessage } from '@/lib/axios/auth/laravel-browser-client'
import { groupAccounts } from '@/utils/journal-entries/groupAccounts'
import { zUuid } from '@/lib/schemas/uuid'
import type { JournalDraft } from '@/features/(protected)/accounting/transactions/journal-entries/model/journal-entries.types'
import { journalReview } from '@/features/(protected)/accounting/transactions/journal-entries/model/journal-entries.schema'

const register = '/accounting/transactions/journal-entries'

export function journalPermissions(can: (ability: string) => boolean) {
  const write = can(APP_ABILITIES.journalWrite) || can(APP_ABILITIES.accountingWrite)
  const read = can(APP_ABILITIES.journalRead)

  return {
    create: can(APP_ABILITIES.journalCreate) && (read || can(APP_ABILITIES.accountingRead)),
    edit: read && write,
    post: write,
    setup: can(APP_ABILITIES.accountingCreate)
  }
}

export function JournalEditorScope({ id, children }: { id?: string; children: ReactNode }) {
  const me = useMeQuery()
  const access = useCurrentTenantAccess()
  const actor = me.data?.user
  const rights = journalPermissions(access.can)

  if (me.isLoading || access.isLoading) return <Alert severity='info'>Verifying journal access…</Alert>

  if (!actor?.id || !access.tenantId || actor.company?.id !== access.tenantId) {
    return (
      <Alert severity='error' action={<Button onClick={() => window.location.reload()}>Retry</Button>}>
        Could not verify your company and sign-in. Check your connection and retry.
      </Alert>
    )
  }

  if (id !== undefined && !zUuid().safeParse(id).success) return <Alert severity='error'>Invalid draft ID.</Alert>

  if (id === undefined ? !rights.create : !rights.edit) {
    return (
      <Alert severity='warning'>
        You do not have access to {id ? 'edit' : 'create'} journal entries and read the required setup.
      </Alert>
    )
  }

  return <Fragment key={`${access.tenantId}:${actor.id}:${id ?? 'new'}`}>{children}</Fragment>
}

type Lookup<T> = {
  data?: T
  isFetching: boolean
  isPaused: boolean
  isError: boolean
  isPlaceholderData: boolean
  refetch: () => Promise<unknown>
}

// Retain only previously verified choices while a refresh is unavailable.
// The keyed scope above also resets this snapshot on actor/company changes.
export function useEditorLookup<T>(label: string, query: Lookup<T>, valid: (data: T) => boolean) {
  const [previous, setPrevious] = useState<T>()
  const loading = query.isFetching
  const failed = query.isPaused || query.isError || query.isPlaceholderData || !query.data || !valid(query.data)
  const current = !loading && !failed ? query.data : undefined

  useEffect(() => {
    if (current) setPrevious(current)
  }, [current])

  return {
    data: current ?? previous,
    blocked: !current,
    notice: loading ? (
      <Alert role='status' severity='info'>
        Checking {label}…
      </Alert>
    ) : failed ? (
      <Alert severity='error' action={<Button onClick={() => void query.refetch()}>Retry</Button>}>
        {query.isPaused ? 'Reconnect to load' : 'Could not verify'} {label}. Saving is disabled until this is resolved.
      </Alert>
    ) : null
  }
}

export function validOptions(rows: { id: string; name: string; status: string }[]) {
  return (
    Array.isArray(rows) &&
    rows.every(
      row =>
        typeof row?.id === 'string' &&
        !!row.id &&
        typeof row.name === 'string' &&
        !!row.name.trim() &&
        row.status === 'active'
    )
  )
}

// Setup store resources currently return only a message, sometimes wrapped by Laravel.
export function setupConfirmed(response: unknown) {
  if (!response || typeof response !== 'object' || 'errors' in response || ('success' in response && !response.success))
    return false
  const result = 'data' in response ? response.data : response

  return (
    !!result &&
    typeof result === 'object' &&
    'message' in result &&
    typeof result.message === 'string' &&
    !('errors' in result) &&
    !('success' in result && !result.success) &&
    /" created(?: successfully)?\.?$/i.test(result.message.trim())
  )
}

type Choice = { id: string }

export function journalIssue(
  entry: {
    date?: unknown
    fundSourceId?: string
    journalNumberId?: string
    journalItems: { accountId: string; description?: string }[]
    referenceNumber?: string
    note?: string
  },
  balanced: boolean,
  accounts: Choice[],
  funds: Choice[],
  numbers?: Choice[]
) {
  if (!dayjs.isDayjs(entry.date) || !entry.date.isValid()) return 'Choose a valid entry date.'
  if (numbers && !numbers.some(option => option.id === entry.journalNumberId)) return 'Choose an active journal number.'
  if (!funds.some(option => option.id === entry.fundSourceId)) return 'Choose an active fund source.'
  if ((entry.referenceNumber?.length ?? 0) > 255) return 'Limit the reference number to 255 characters.'
  if ((entry.note?.length ?? 0) > 500) return 'Limit the note to 500 characters.'
  const missing = entry.journalItems.findIndex(line => !accounts.some(option => option.id === line.accountId))

  if (missing >= 0) return `Choose an active posting account on line ${missing + 1}.`
  const long = entry.journalItems.findIndex(line => (line.description?.length ?? 0) > 250)

  if (long >= 0) return `Limit the description on line ${long + 1} to 250 characters.`
  if (!balanced) return 'Check every line and balance debits and credits after tax before saving.'

  return null
}

export function useJournalSetup() {
  const me = useMeQuery()
  const access = useCurrentTenantAccessQuery(useCurrentTenantAccess().state)
  const accounts = useEditorLookup('accounts', useAccountsTreeQuery(), response => Array.isArray(response.data))

  const funds = useEditorLookup('fund sources', useFundSourcesQuery({ isPaginated: false }), response =>
    validOptions(response.data)
  )

  const taxes = useEditorLookup(
    'tax rates',
    useTaxesQuery({ isPaginated: false }),
    response =>
      validOptions(response.data) && response.data.every(row => Number(row.rate) > 0 && Number(row.rate) <= 100)
  )

  const posting = useMemo(
    () => accounts.data && groupAccounts(accounts.data.data).filter(account => account.status === 'active'),
    [accounts.data]
  )

  const verified = me.isSuccess && !me.isPaused && !me.isFetching
  const authorized = access.isSuccess && !access.isPaused && !access.isFetching

  return {
    accounts: posting,
    funds: funds.data?.data,
    taxes: taxes.data?.data,
    blocked: !verified || !authorized || accounts.blocked || funds.blocked || taxes.blocked,
    notice: (
      <>
        {(me.isFetching || access.isFetching) && <Alert severity='info'>Verifying journal access…</Alert>}
        {!authorized && !access.isFetching && (
          <Alert severity='error' action={<Button onClick={() => void access.refetch()}>Retry</Button>}>
            Reconnect to verify company permissions.
          </Alert>
        )}
        {!verified && !me.isFetching && (
          <Alert severity='error' action={<Button onClick={() => void me.refetch()}>Retry</Button>}>
            Reconnect to verify your sign-in.
          </Alert>
        )}
        {accounts.notice}
        {funds.notice}
        {taxes.notice}
        {posting?.length === 0 && (
          <Alert severity='warning'>Set up active posting accounts before entering a journal.</Alert>
        )}
        {funds.data?.data.length === 0 && <Alert severity='warning'>An active fund source is required.</Alert>}
      </>
    )
  }
}

export function validDraft(entry: JournalDraft, id: string) {
  return (
    journalReview.safeParse(entry).success &&
    !entry.sourceLinked &&
    entry.id === id &&
    entry.status === 'draft' &&
    !!entry.date &&
    dayjs(entry.date).format('YYYY-MM-DD') === entry.date &&
    typeof entry.prefix === 'string' &&
    ['general', 'adjusting', 'closing'].includes(entry.type) &&
    typeof entry.fundSourceId === 'string' &&
    typeof (entry.note ?? '') === 'string' &&
    typeof (entry.referenceNumber ?? '') === 'string' &&
    Number.isInteger(entry.journalNumber) &&
    Array.isArray(entry.journalItems) &&
    entry.journalItems.length >= 2 &&
    entry.journalItems.every(
      line =>
        typeof line?.accountId === 'string' &&
        !!line.accountId &&
        typeof (line.description ?? '') === 'string' &&
        typeof (line.taxId ?? '') === 'string' &&
        Number.isFinite(line.debit) &&
        Number.isFinite(line.credit)
    )
  )
}

export function sameDraft(original: JournalDraft, latest: JournalDraft | undefined) {
  return !!latest && hashKey([original]) === hashKey([latest])
}

export function journalError(error: unknown) {
  if (error instanceof UnconfirmedWrite) return error.message

  if (isAxiosError(error)) {
    const fields = error.response?.data?.errors

    const message =
      fields &&
      Object.values(fields)
        .flat()
        .find(value => typeof value === 'string')

    if (message) return String(message)
    if (error.response?.status === 403) return 'Access denied. Check your company and journal permissions.'
    if (!error.response || error.response.status >= 500)
      return 'Save not confirmed. Check the register or setup list before retrying.'
  }

  return extractLaravelErrorMessage(error, 'Could not save. Review the entry and try again.')
}

export function useJournalSave<T>(write: (input: T) => Promise<unknown>, check?: () => Promise<void>) {
  const router = useRouter()
  const mounted = useRef(false)
  const lock = useRef(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  useEffect(() => {
    mounted.current = true

    return () => {
      mounted.current = false
    }
  }, [])

  async function submit(input: T) {
    if (!mounted.current || lock.current) return
    lock.current = true
    setError('')
    setBusy(true)

    try {
      if (check) await check()
      if (!mounted.current) return
      await write(input)
    } catch (reason) {
      lock.current = false

      if (mounted.current) {
        setError(journalError(reason))
        setBusy(false)
      }

      return
    }

    if (mounted.current) router.replace(register)
  }

  return { submit, busy, error, close: () => router.push(register) }
}
