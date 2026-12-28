import assert from 'node:assert/strict'
import test from 'node:test'

import { renderToStaticMarkup } from 'react-dom/server'
import { useForm } from 'react-hook-form'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import dayjs from 'dayjs'

import { UnconfirmedWrite } from '@/features/(protected)/accounting/shared/financial-command'
import JournalItemRow from '@/views/(protected)/accounting/transactions/journal-entries/components/JournalItemRow'
import { journalBalance } from '@/features/(protected)/accounting/transactions/journal-entries/model/journal-balance'
import CurrentTenantAccessProvider from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { createEmptyCurrentTenantAccessState } from '@/features/auth/access/model/access.schema'
import {
  JournalEditorScope,
  journalError,
  journalIssue,
  journalPermissions,
  sameDraft,
  setupConfirmed,
  useEditorLookup,
  validDraft,
  validOptions
} from '@/views/(protected)/accounting/transactions/journal-entries/components/JournalEditor'

const id = '815a744a-f36b-4920-a957-1a673947a2ca'
const companyId = 'b08b2676-84c0-4ed8-924d-5467c65cd94d'

const draft = {
  id,
  version: 'a'.repeat(64),
  sourceLinked: false,
  date: '2026-01-01',
  prefix: 'JV',
  journalNumber: 1,
  status: 'draft',
  type: 'general',
  fundSourceId: 'fund',
  journalItems: [
    { accountId: 'a', debit: 0.05, credit: 0, taxId: 'tax' },
    { accountId: 'b', debit: 0, credit: 0.06 }
  ]
}

test('journal and setup permissions follow separate backend abilities', () => {
  const permissions = (...keys: string[]) => journalPermissions(key => keys.includes(key))

  assert.deepEqual(permissions('journal.read', 'journal.create'), {
    create: true,
    edit: false,
    post: false,
    setup: false
  })
  assert.deepEqual(permissions('journal.read', 'accounting.write'), {
    create: false,
    edit: true,
    post: true,
    setup: false
  })
  assert.equal(permissions('journal.read', 'journal.write').edit, true)
  assert.equal(permissions('accounting.read', 'journal.write').edit, false)
  assert.equal(permissions('accounting.read', 'journal.create', 'accounting.create').setup, true)
  assert.equal(permissions('accounting.create').create, false)
})

test('mismatched or unidentified operators cannot mount an editor', () => {
  const client = new QueryClient()
  const access = createEmptyCurrentTenantAccessState(companyId)

  access.data.fullAccess = true

  function render(actorId: number, company: string) {
    client.setQueryData(['auth', 'me'], { user: { id: actorId, company: { id: company } } })

    return renderToStaticMarkup(
      <QueryClientProvider client={client}>
        <CurrentTenantAccessProvider initialState={access}>
          <JournalEditorScope id={id}>verified draft editor</JournalEditorScope>
        </CurrentTenantAccessProvider>
      </QueryClientProvider>
    )
  }

  assert.doesNotMatch(render(1, id), /verified draft editor/)
  assert.doesNotMatch(render(0, companyId), /verified draft editor/)
  assert.match(render(1, companyId), /verified draft editor/)
  client.clear()
})

test('draft preflight rejects a changed line, header, status, ID or missing record', () => {
  assert.equal(validDraft(draft, id), true)
  assert.equal(validDraft(draft, companyId), false)
  assert.equal(validDraft({ ...draft, status: 'posted' }, id), false)
  assert.equal(validDraft({ ...draft, sourceLinked: true }, id), false)
  assert.equal(validDraft({ ...draft, version: 'invalid' }, id), false)
  assert.equal(sameDraft(draft, structuredClone(draft)), true)
  assert.equal(sameDraft(draft, undefined), false)

  for (const patch of [
    { version: 'b'.repeat(64) },
    { sourceLinked: true },
    { note: 'new' },
    { status: 'posted' },
    { id: companyId },
    { journalItems: draft.journalItems.slice(1) }
  ]) {
    assert.equal(sameDraft(draft, { ...draft, ...patch }), false)
  }
})

test('draft lines keep debit and credit currency-neutral and allow clearing unavailable tax', () => {
  function Probe() {
    const { control, register } = useForm({ defaultValues: { journalItems: draft.journalItems } })

    return (
      <JournalItemRow
        control={control}
        register={register}
        index={0}
        availableAccounts={[]}
        availableTaxes={[]}
        isLastRow={false}
        isSubmitting={false}
        isSuccess={false}
        isDeleteDisabled
        shouldAutoFocus={false}
        onAppend={() => {}}
        handleRemoveRow={() => {}}
      />
    )
  }

  const html = renderToStaticMarkup(<Probe />)

  assert.match(html, /Clear unavailable VAT · line 1/)
  assert.match(html, /aria-label="Debit, line 1"/)
  assert.match(html, /aria-label="Credit, line 1"/)
  assert.doesNotMatch(html, /₱|&#8369;|&#x20b1;/i)
})

test('exact tax-inclusive totals still require a valid date and live posting choices', () => {
  const entry = { ...draft, date: dayjs(draft.date), journalNumberId: 'series' }
  const tax = [{ id: 'tax', name: 'VAT', rate: 10, journalInputVat: true, status: 'active' as const }]
  const funds = [{ id: 'fund' }]
  const accounts = ['a', 'b'].map(id => ({ id, type: 'expense' as const, is_posting: true, status: 'active' as const }))
  const series = [{ id: 'series' }]
  const totals = journalBalance(entry.journalItems, tax, accounts)

  assert.equal(totals.debitTotalWithTax, 0.06)
  assert.equal(journalIssue(entry, totals.canSubmit, accounts, funds, series), null)
  assert.match(journalIssue(entry, true, [], funds)!, /posting account/)
  assert.match(journalIssue(entry, true, accounts, [])!, /fund source/)
  assert.match(journalIssue(entry, true, accounts, funds, [])!, /journal number/)
  assert.match(journalIssue({ ...entry, date: dayjs('invalid') }, true, accounts, funds)!, /date/)
  assert.match(journalIssue(entry, journalBalance(entry.journalItems, []).canSubmit, accounts, funds)!, /balance/)
})

test('failed, paused and malformed lookups block submission and offer retry instead of empty results', () => {
  function Probe({ failed, paused }: { failed: boolean; paused: boolean }) {
    const lookup = useEditorLookup(
      'fund sources',
      {
        data: [{ id: 'f', name: 'Fund', status: failed || paused ? 'active' : 'inactive' }],
        isFetching: false,
        isError: failed,
        isPaused: paused,
        isPlaceholderData: false,
        refetch: async () => {}
      },
      validOptions
    )

    assert.equal(lookup.blocked, true)
    assert.equal(lookup.data, undefined)

    return lookup.notice
  }

  for (const [failed, paused] of [
    [true, false],
    [false, true],
    [false, false]
  ]) {
    assert.match(renderToStaticMarkup(<Probe failed={failed} paused={paused} />), /Retry/)
  }
})

test('unknown financial outcomes stay actionable; only confirmed setup receipts close the modal', () => {
  assert.match(journalError(new UnconfirmedWrite(new Error('timeout'))), /Check the register/)

  for (const message of [
    '\"Series\" created successfully',
    'Fund source \"Fund\" created successfully.',
    'Tax \"VAT\" created'
  ]) {
    assert.equal(setupConfirmed({ data: { message } }), true)
    assert.equal(setupConfirmed({ message }), true)
  }

  for (const invalid of [null, {}, { message: 'Failed' }, { success: false, message: 'Tax \"VAT\" created' }]) {
    assert.equal(setupConfirmed(invalid), false)
  }
})
