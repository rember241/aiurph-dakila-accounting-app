import assert from 'node:assert/strict'
import { test } from 'node:test'

import dayjs from 'dayjs'

import { journalBalance } from '../../src/features/(protected)/accounting/transactions/journal-entries/model/journal-balance'
import {
  CreateJournalEntrySchema,
  EditJournalEntrySchema
} from '../../src/features/(protected)/accounting/transactions/journal-entries/model/journal-entries.schema'

const draft = {
  journalNumberId: 'series',
  prefix: 'JV',
  journalNumber: 1,
  type: 'general',
  fundSourceId: 'fund',
  date: dayjs('2026-12-01'),
  status: 'draft'
}

const debit = { accountId: 'a', debit: '0.30', credit: '' }
const credit = { accountId: 'b', debit: 0, credit: 0.3 }

for (const schema of [CreateJournalEntrySchema, EditJournalEntrySchema]) {
  test(`${schema === CreateJournalEntrySchema ? 'create' : 'edit'} validates raw input and submits numeric sides`, () => {
    const entry = schema.parse({ ...draft, journalItems: [debit, credit] })

    assert.deepEqual(entry.journalItems, [{ accountId: 'a', debit: 0.3, credit: 0 }, credit])
    assert.equal(entry.date, '2026-12-01')

    for (const invalid of ['', 0, '-1', '0.301', '12x', '1e3', Infinity, NaN, '9007199254740993.01']) {
      const line = { ...debit, debit: invalid }

      assert.equal(schema.safeParse({ ...draft, journalItems: [line, credit] }).success, false)
    }

    assert.equal(schema.safeParse({ ...draft, journalItems: [{ ...debit, credit: 1 }, credit] }).success, false)
  })
}

test('a balanced pair does not mask an invalid extra line or missing tax', () => {
  for (const extra of [{}, { debit: 1, credit: 1 }, { credit: -1 }, { credit: '0.009' }, { ...debit, taxId: 'gone' }]) {
    const result = journalBalance([debit, credit, extra], [])

    assert.equal(result.canSubmit, false)
    assert.ok(result.errors[2]?.error)
  }
})

test('compares decimal totals exactly and reports a one-cent difference', () => {
  const lines = [{ debit: '0.10' }, { debit: 0.2 }]

  assert.equal(journalBalance([...lines, credit], []).canSubmit, true)
  assert.equal(journalBalance([...lines, { credit: '0.31' }], []).balanceDifference, 0.01)
  assert.equal(journalBalance([], []).canSubmit, false)
})

const expense = { id: 'a', type: 'expense', status: 'active', is_posting: true } as const
const vat = { id: 'vat', name: 'VAT', rate: 10, status: 'active', journalInputVat: true } as const
const line = { accountId: expense.id, debit: '0.05', taxId: vat.id }

test('rounds half cents on each line before grouping and includes manual rows', () => {
  const result = journalBalance([line, line, { debit: '0.01' }, { credit: '0.13' }], [vat], [expense])

  assert.equal(result.taxTotals[0].debit, 0.02)
  assert.equal(result.debitTotalWithTax, 0.13)
  assert.equal(result.canSubmit, true)
  assert.equal(journalBalance([debit, credit], [vat], [expense]).taxTotals.length, 0)
  const tiny = journalBalance([{ ...line, debit: '0.01' }, { credit: '0.01' }], [vat], [expense])

  assert.equal(tiny.canSubmit, true)
  assert.deepEqual(tiny.taxTotals, [])
})

test('stale, unclassified and incompatible tags never generate VAT or permit saving', () => {
  for (const taxes of [
    [],
    [{ ...vat, journalInputVat: undefined }],
    [{ ...vat, journalInputVat: false }],
    [{ ...vat, status: 'inactive' as const }],
    [{ ...vat, name: 'Output VAT' }],
    [{ ...vat, name: 'VAT 12%' }]
  ]) {
    const result = journalBalance([line, { credit: '0.05' }], taxes, [expense])

    assert.equal(result.canSubmit, false)
    assert.equal(result.errors[0]?.field, 'taxId')
    assert.deepEqual(result.taxTotals, [])
  }
})

test('rejects credit and non-expense tags even when the calculated VAT rounds to zero', () => {
  for (const amount of ['0.01', '0.05']) {
    const taggedCredit = { ...line, debit: '', credit: amount }
    const result = journalBalance([taggedCredit, { debit: amount }], [vat], [expense])

    assert.equal(result.errors[0]?.field, 'taxId')
    assert.equal(result.canSubmit, false)
    assert.deepEqual(result.taxTotals, [])

    for (const accounts of [[], [{ ...expense, type: 'asset' as const }], [{ ...expense, is_posting: false }]]) {
      const invalid = journalBalance([{ ...line, debit: amount }, { credit: amount }], [vat], accounts)

      assert.equal(invalid.canSubmit, false)
      assert.equal(invalid.errors[0]?.field, 'taxId')
      assert.deepEqual(invalid.taxTotals, [])
    }
  }
})
