import { z } from 'zod'

import { isReportAmount, ReportDecimal, reportTotals, type ReportAmount } from '../../../reports/report-money'
import type { FundSourceActivityQuery } from './fund-sources.types'

// Enum
const FUND_SOURCE_STATUS = ['active', 'inactive'] as const

// Schema for creating a new fund source
export const CreateFundSourceSchema = z.object({
  name: z.string().min(1, { error: 'Required' }),
  status: z.enum(FUND_SOURCE_STATUS)
})

const amount = z.custom<ReportAmount>(isReportAmount)
const count = z.int().nonnegative()
const totals = z.object({ debit: amount, credit: amount, netActivity: amount, entryCount: count })

const line = z.object({
  lineId: z.string().min(1),
  entryId: z.string().min(1),
  date: z.iso.date(),
  journalNumber: z.string(),
  referenceNumber: z.string(),
  accountCode: z.string(),
  accountName: z.string(),
  description: z.string(),
  type: z.enum(['debit', 'credit']),
  amount
})

const account = z.object({
  id: z.string().min(1), code: z.string(), name: z.string(), debit: amount, credit: amount
})

export const fundActivitySchema = z.object({
  fundSource: CreateFundSourceSchema.extend({ id: z.string(), archived: z.boolean() }),
  period: z.object({ from: z.iso.date().nullable(), to: z.iso.date().nullable() }),
  basis: z.literal('posted_journal_activity'),
  notice: z.string(),
  totals: totals.extend({ lineCount: count }),
  unassigned: totals,
  accounts: z.array(account).nullable(),
  lines: z.object({
    data: z.array(line),
    meta: z.object({ total: count, current_page: z.int().positive(), per_page: z.int().positive(), last_page: z.int().positive() })
  })
})

export function readFundActivity(payload: unknown, fund: string, query: FundSourceActivityQuery) {
  const parsed = fundActivitySchema.safeParse(payload)
  const invalid = new Error('Invalid fund activity response.')

  if (!parsed.success) throw invalid
  const { accounts, fundSource, period, lines, totals: summary, unassigned } = parsed.data
  const { total, current_page: page, per_page: size } = lines.meta

  if (
    fundSource.id !== fund ||
    period.from !== (query.dateFrom ?? null) || period.to !== (query.dateTo ?? null) ||
    !!accounts !== !!(period.from && period.to) ||
    page !== (query.page ?? 1) || size !== (query.perPage ?? 10) ||
    lines.meta.last_page !== Math.max(1, Math.ceil(total / size)) ||
    (query.lineAccountId ? total > summary.lineCount : total !== summary.lineCount) ||
    lines.data.length !== Math.max(0, Math.min(size, total - (page - 1) * size)) ||
    new Set(lines.data.map(row => row.lineId)).size !== lines.data.length ||
    lines.data.some(row => (period.from && row.date < period.from) || (period.to && row.date > period.to)) ||
    [summary, unassigned].some(row => !new ReportDecimal(row.debit).minus(row.credit).eq(row.netActivity))
  ) throw invalid

  if (accounts) {
    const sum = reportTotals(accounts)

    if (new Set(accounts.map(row => row.id)).size !== accounts.length ||
      !sum.debit.eq(summary.debit) || !sum.credit.eq(summary.credit)) throw invalid
  }

  return parsed.data
}
