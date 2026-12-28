import { z } from 'zod'
import type { Dayjs } from 'dayjs'
import dayjs from 'dayjs'
import Decimal from 'decimal.js'

import { journalTotals, validateJournalLine } from './journal-balance'
import { zUuid } from '@/lib/schemas/uuid'

// Enums
const JOURNAL_TYPES = ['general', 'adjusting', 'closing']
const JOURNAL_STATUSES = ['posted', 'draft']

export const journalVersion = z.string().length(64).regex(/^[0-9a-f]+$/)

export const journalReview = z.object({ id: zUuid(), version: journalVersion, sourceLinked: z.boolean() })

const storedAmount = z.number().positive().max(999999999999.99).refine(value => new Decimal(value).dp() <= 2).nullable()

// Reject malformed reads before a row can be reviewed or passed to a command.
// Unbalanced historical entries remain readable, with a warning on their lines.
export const journalRow = journalReview.extend({
  prefix: z.string(),
  journalNumber: z.number().int(),
  type: z.string(),
  date: z.iso.date().nullable(),
  dateReviewRequired: z.boolean().optional(),
  status: z.enum(['draft', 'posted', 'void']),
  fundSource: z.string(),
  referenceNumber: z.string(),
  note: z.string().nullish(),
  amount: storedAmount,
  amountReviewRequired: z.boolean().optional(),
  journalItems: z.array(z.object({
    accountCode: z.string(),
    accountName: z.string(),
    type: z.enum(['debit', 'credit']),
    amount: storedAmount,
    taxName: z.string().nullish(),
    taxRate: z.number().nullish(),
    description: z.string().nullish(),
    isGeneratedInputVat: z.boolean().nullable()
  }))
})
  .refine(row => (row.date === null) === (row.dateReviewRequired === true))
  .refine(row => {
    const totals = journalTotals(row)
    const review = !totals || (row.status === 'posted' && !totals.matchesHeader)

    return review === (row.amountReviewRequired === true)
  })

// Schema for nested journal items when creating new journal entries
const JournalItemSchema = z.object({
  accountId: z.string().min(1, { error: 'Required' }),
  description: z.string().max(250).optional(),
  taxId: z.string().optional(),
  debit: z.unknown().optional(),
  credit: z.unknown().optional()
}).transform((line, ctx) => {
  const result = validateJournalLine(line)

  if ('error' in result) {
    ctx.addIssue({ code: 'custom', path: [result.field === 'both' ? 'debit' : result.field], message: result.error })

    return z.NEVER
  }

  return { ...line, debit: result.debit.toNumber(), credit: result.credit.toNumber() }
})

// Schema for creating a new journal entry
export const CreateJournalEntrySchema = z.object({
  journalNumberId: z.string().min(1, { error: 'Required' }),
  date: z.instanceof(dayjs as any, { error: 'Required' }).transform(val => (val as Dayjs).format('YYYY-MM-DD')),
  type: z.enum(JOURNAL_TYPES, { error: 'Required' }).default('general'),
  fundSourceId: z.string().min(1, { error: 'Required' }),
  referenceNumber: z.string().max(255).optional(),
  note: z.string().max(500).optional(),
  status: z.enum(JOURNAL_STATUSES),
  journalItems: z.array(JournalItemSchema).min(2)
})

// Schema for editing a journal entry
export const EditJournalEntrySchema = CreateJournalEntrySchema.omit({ journalNumberId: true }).extend({
  prefix: z.string(),
  journalNumber: z.number()
})
