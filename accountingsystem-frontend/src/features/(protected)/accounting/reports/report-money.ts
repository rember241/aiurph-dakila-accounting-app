import Decimal from 'decimal.js'

import type { AccountTransaction } from '../setup/chart-of-accounts/model/accounts.types'

const ledgerUnits = new Intl.NumberFormat('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })

export type ReportAmount = number | string
export type ReportTransaction<T extends ReportAmount = ReportAmount> = Omit<
  AccountTransaction,
  'debit' | 'credit' | 'balance'
> & { debit: T; credit: T; balance: T }

// Keep aggregate precision local to reports, including sums above the database column width.
export const ReportDecimal = Decimal.clone({ precision: 80, rounding: Decimal.ROUND_HALF_UP })

export function isReportAmount(value: unknown): value is ReportAmount {
  return typeof value === 'number'
    ? Number.isFinite(value) && Math.abs(value) < 1e13
    : typeof value === 'string' && /^-?(?:0|[1-9]\d*)\.\d{2}$/.test(value)
}

export function formatReportMoney(value: ReportAmount | Decimal | null | undefined) {
  if (value == null) return '—'

  const amount = new ReportDecimal(value)
  const [whole, cents] = amount.abs().toFixed(2).split('.')

  // Older Intl implementations coerce decimal strings to floating point.
  const text = ledgerUnits
    .formatToParts(BigInt(whole))
    .map(part => (part.type === 'fraction' ? cents : part.value))
    .join('')

  return amount.lt(0) && (whole !== '0' || cents !== '00') ? `(${text})` : text
}

export function reportTotals(rows: readonly { debit: ReportAmount; credit: ReportAmount }[]) {
  return rows.reduce(
    (sum, row) => ({ debit: sum.debit.plus(row.debit), credit: sum.credit.plus(row.credit) }),
    { debit: new ReportDecimal(0), credit: new ReportDecimal(0) }
  )
}

export function formatVariancePercent(current: ReportAmount, previous: ReportAmount) {
  const base = new ReportDecimal(previous).abs()

  if (base.lt('0.01')) return '—'

  return `${new ReportDecimal(current).minus(previous).times(100).div(base).toFixed(2)}%`
}
