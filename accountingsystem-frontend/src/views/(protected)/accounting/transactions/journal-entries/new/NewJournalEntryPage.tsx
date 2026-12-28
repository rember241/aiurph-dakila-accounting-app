'use client'

import { useState } from 'react'

import { Alert } from '@mui/material'

import CustomPageHeader from '@components/app/CustomPageHeader'
import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { useCreateJournalEntryMutation } from '@/features/(protected)/accounting/transactions/journal-entries/api/journal-entries.queries'
import {
  useCreateJournalNumberMutation,
  useJournalNumbersQuery
} from '@/features/(protected)/accounting/setup/transaction-series/api/transaction-series.queries'
import { useCreateFundSourceMutation } from '@/features/(protected)/accounting/setup/fund-sources/api/fund-sources.queries'
import { useCreateTaxMutation } from '@/features/(protected)/accounting/setup/taxes/api/taxes.queries'
import {
  JournalEditorScope,
  journalPermissions,
  setupConfirmed,
  useEditorLookup,
  useJournalSave,
  useJournalSetup,
  validOptions
} from '../components/JournalEditor'
import CreateJournalEntryForm from './components/CreateJournalEntryForm'
import NewJournalNumberModal from './components/NewJournalNumberModal'
import NewFundSourceModal from './components/NewFundSourceModal'
import NewTaxModal from './components/NewTaxModal'

export default function NewJournalEntryPage() {
  return (
    <JournalEditorScope>
      <NewEntry />
    </JournalEditorScope>
  )
}

function NewEntry() {
  const rights = journalPermissions(useCurrentTenantAccess().can)
  const [modal, setModal] = useState<'series' | 'fund' | 'tax' | null>(null)
  const setup = useJournalSetup()

  const series = useEditorLookup(
    'journal numbers',
    useJournalNumbersQuery({ isPaginated: false }),
    response =>
      validOptions(response.data) && response.data.every(row => !!row.prefix && Number(row.startingNumber) > 0)
  )

  const create = useCreateJournalEntryMutation()
  const save = useJournalSave(create.mutateAsync)
  const number = useCreateJournalNumberMutation()
  const fund = useCreateFundSourceMutation()
  const tax = useCreateTaxMutation()
  const blocked = setup.blocked || series.blocked

  async function add<T>(write: (input: T) => Promise<unknown>, input: T) {
    if (!rights.setup || blocked || save.busy)
      throw new Error('Check your setup access and retry once the lists are available.')

    if (!setupConfirmed(await write(input))) {
      throw new Error('Creation was not confirmed. Check the setup list before trying again.')
    }

    setModal(null)
  }

  return (
    <>
      <CustomPageHeader title='New Journal Entry' description='Record a new transaction' />
      {setup.notice}
      {series.notice}
      {series.data?.data.length === 0 && <Alert severity='warning'>An active journal number is required.</Alert>}
      {series.data && setup.funds && setup.accounts && setup.taxes && (
        <CreateJournalEntryForm
          journalNumbers={series.data.data}
          fundSources={setup.funds}
          taxes={setup.taxes}
          accounts={setup.accounts}
          onSubmit={save.submit}
          isSubmitting={save.busy}
          isSuccess={create.isSuccess}
          blocked={blocked || (rights.setup && modal !== null)}
          error={save.error}
          onClose={save.close}
          openJournalNumberModal={() => setModal('series')}
          openFundSourceModal={() => setModal('fund')}
          openTaxModal={() => setModal('tax')}
        />
      )}
      {rights.setup && modal === 'series' && (
        <NewJournalNumberModal
          open
          onClose={() => setModal(null)}
          onSubmit={values => add(number.mutateAsync, values)}
          isSubmitting={number.isPending}
        />
      )}
      {rights.setup && modal === 'fund' && (
        <NewFundSourceModal
          open
          onClose={() => setModal(null)}
          onSubmit={values => add(fund.mutateAsync, values)}
          isSubmitting={fund.isPending}
        />
      )}
      {rights.setup && modal === 'tax' && (
        <NewTaxModal
          open
          onClose={() => setModal(null)}
          onSubmit={values => add(tax.mutateAsync, values)}
          isSubmitting={tax.isPending}
        />
      )}
    </>
  )
}
