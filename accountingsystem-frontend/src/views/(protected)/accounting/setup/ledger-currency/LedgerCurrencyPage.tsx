'use client'

import { useEffect, useRef, useState, type FormEvent } from 'react'

import Link from 'next/link'

import { Alert, Button, Checkbox, Divider, FormControlLabel, LinearProgress, Paper, Stack, Typography } from '@mui/material'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'

import CustomPageHeader from '@components/app/CustomPageHeader'
import {
  confirmLedgerCurrency,
  fetchLedgerCurrency,
  hasLedgerCoverage,
  ledgerCurrencyKey,
  refreshConfirmedLedger,
  requiresAccountant,
  type LedgerCurrency,
  type LedgerReview
} from '@/features/(protected)/accounting/setup/ledger-currency/api'
import { useSetupReadCompanyId } from '@/features/(protected)/accounting/setup/setup-company'
import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import { useMeQuery } from '@/features/auth/api/auth.queries'
import type { AccountingIdentity } from '@/lib/axios/accounting-session'

function LedgerReviewForm({ ledger, pending, onConfirm }: {
  ledger: LedgerCurrency
  pending: boolean
  onConfirm: (review: LedgerReview) => void
}) {
  const [confirmed, setConfirmed] = useState(false)
  const [qualified, setQualified] = useState(false)
  const needsReview = requiresAccountant(ledger)
  const ready = confirmed && (!needsReview || qualified)

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (ready && !pending) onConfirm({ confirmed, qualified_review: qualified })
  }

  return (
    <Stack component='form' aria-label='Confirm ledger currency' onSubmit={submit} spacing={3}>
      <Typography variant='h5' component='h3'>Philippine peso (PHP)</Typography>
      <Typography>
        Confirmation labels the entire ledger without changing any amounts. Corrections require a separate review.
        If evidence is missing or the books use another currency, leave the currency unconfirmed.
      </Typography>
      <Stack spacing={1} sx={{
        '& label': { minHeight: 44, mr: 0 },
        '& .Mui-focusVisible': { outline: '2px solid var(--mui-palette-text-primary)' },
        '& .MuiCheckbox-root:not(.Mui-checked):not(.Mui-disabled) svg path': { stroke: 'var(--mui-palette-text-primary)' }
      }}>
        <FormControlLabel
          control={<Checkbox required checked={confirmed} disabled={pending} onChange={event => setConfirmed(event.target.checked)} />}
          label='I confirm that all company books use PHP, including opening balances, historical entries and comparative periods.'
        />
        {needsReview && (
          <FormControlLabel
            control={<Checkbox required checked={qualified} disabled={pending} onChange={event => setQualified(event.target.checked)} />}
            label='A qualified accountant has reviewed these books and verified that all historical amounts are in PHP.'
          />
        )}
      </Stack>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={3} sx={{ '& button, & a': { minHeight: 44 } }}>
        <Button type='submit' variant='contained' loading={pending} disabled={!ready}>Confirm PHP</Button>
        <Button component={Link} href='/home' variant='outlined' disabled={pending} sx={{ color: 'text.primary', borderColor: 'text.secondary' }}>
          Leave unconfirmed
        </Button>
      </Stack>
    </Stack>
  )
}

export function LedgerCurrencyDetails({ ledger, pending, onConfirm, error, reload }: {
  ledger: LedgerCurrency
  pending: boolean
  onConfirm: (review: LedgerReview) => void
  error: Error | null
  reload: () => void
}) {
  const status = isAxiosError(error) ? error.response?.status : undefined
  const confirmed = ledger.status === 'confirmed'
  const coverage = hasLedgerCoverage(ledger)

  return (
    <Paper sx={{ maxWidth: 820, p: { xs: 4, sm: 6 } }}>
      <Stack spacing={4}>
        <Stack spacing={1}>
          <Typography variant='h4' component='h2' sx={{ overflowWrap: 'anywhere' }}>{ledger.company_name}</Typography>
          <Typography sx={{ fontVariantNumeric: 'tabular-nums' }}>
            {ledger.entry_count.toLocaleString('en-PH')} journal {ledger.entry_count === 1 ? 'entry' : 'entries'}
            {!coverage ? ' · Dates unavailable' : ledger.entry_count > 0 && ` · ${ledger.first_date} to ${ledger.last_date}`}
          </Typography>
        </Stack>
        {confirmed ? (
          <Alert severity='success' role='status'>
            Ledger currency confirmed: Philippine peso (PHP). Amounts remain as recorded.
          </Alert>
        ) : error || !coverage ? (
          <Stack spacing={3} alignItems='flex-start'>
            <Alert severity='error'>
              {!coverage ? 'Journal dates are unavailable. Leave the currency unconfirmed until you can verify the full history.'
                : status === 409 ? 'The ledger changed during your review. Reload and check the latest details before confirming.'
                : status === 403 ? 'You can no longer confirm this currency. Reload to check your access.'
                : status === 422 ? 'The confirmation was not accepted. Reload and check all required declarations.'
                : 'Could not verify whether the currency was saved. Reload to check its status before trying again.'}
            </Alert>
            <Button variant='outlined' onClick={reload} sx={{ color: 'text.primary', borderColor: 'text.secondary' }}>
              Reload ledger
            </Button>
          </Stack>
        ) : (
          <>
            <Alert severity='warning' role='status'>
              Currency hasn’t been confirmed. Amounts are shown as recorded, without conversion.
            </Alert>
            {ledger.can_confirm ? (
              <>
                <Divider />
                <LedgerReviewForm key={ledger.version} ledger={ledger} pending={pending} onConfirm={onConfirm} />
              </>
            ) : <Typography>Only the company owner can confirm the ledger currency.</Typography>}
          </>
        )}
      </Stack>
    </Paper>
  )
}

function CurrentLedger({ identity }: { identity: AccountingIdentity }) {
  const { companyId } = identity
  const client = useQueryClient()
  const region = useRef<HTMLDivElement>(null)
  const restoreFocus = useRef(false)
  const submitting = useRef(false)
  const queryKey = ledgerCurrencyKey(companyId)

  const query = useQuery({
    queryKey,
    queryFn: ({ signal }) => fetchLedgerCurrency(companyId, signal),
    retry: false,
    networkMode: 'always',
    refetchOnMount: 'always',
    refetchOnWindowFocus: false,
    refetchOnReconnect: false
  })

  const save = useMutation({
    mutationFn: ({ ledger, review }: { ledger: LedgerCurrency; review: LedgerReview }) =>
      confirmLedgerCurrency(identity, ledger, review),
    retry: false,
    networkMode: 'always',
    onSuccess: saved => refreshConfirmedLedger(client, saved),
    onSettled: () => {
      submitting.current = false
      restoreFocus.current = true
    }
  })

  useEffect(() => {
    if (!restoreFocus.current || query.isFetching || save.isPending) return
    restoreFocus.current = false
    region.current?.focus()
  }, [query.isFetching, save.isPending, save.status])

  function reload() {
    restoreFocus.current = true
    save.reset()
    void query.refetch()
  }

  return (
    <div ref={region} tabIndex={-1}>
      {query.isFetching ? <LinearProgress aria-label='Loading ledger currency' /> : query.isSuccess ? (
        <LedgerCurrencyDetails
          ledger={query.data}
          pending={save.isPending}
          error={save.error}
          reload={reload}
          onConfirm={review => {
            if (submitting.current || save.isPending || save.isError) return
            submitting.current = true
            save.mutate({ ledger: query.data, review })
          }}
        />
      ) : (
        <Alert severity='error' action={<Button color='inherit' onClick={reload}>Retry</Button>}>
          Could not load ledger currency. Check your connection and access.
        </Alert>
      )}
    </div>
  )
}

export default function LedgerCurrencyPage() {
  const companyId = useSetupReadCompanyId([APP_ABILITIES.accountingRead])
  const user = useMeQuery().data?.user

  return (
    <>
      <CustomPageHeader title='Ledger currency' />
      {companyId && user
        ? <CurrentLedger key={`${companyId}:${user.id}`} identity={{ companyId, actorId: user.id }} />
        : <Alert severity='warning'>Accounting read access is required to view ledger currency setup.</Alert>}
    </>
  )
}
