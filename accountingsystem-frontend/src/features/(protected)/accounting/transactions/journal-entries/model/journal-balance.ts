import Decimal from 'decimal.js'

import type { TaxColumn } from '@/features/(protected)/accounting/setup/taxes/model/taxes.types'
import { compatibleInputVat } from '@/features/(protected)/accounting/setup/taxes/model/taxes.schema'
import type { AccountGroup } from '@/features/(protected)/accounting/setup/chart-of-accounts/model/accounts.types'

type Line = { accountId?: string; debit?: unknown; credit?: unknown; taxId?: string }
type Tax = Pick<TaxColumn, 'id' | 'name' | 'rate' | 'status'> & { journalInputVat?: boolean }
type Account = Pick<AccountGroup, 'id' | 'type' | 'status' | 'is_posting'>
type TaxTotal = Tax & { debit: Decimal; credit: Decimal }
type AmountIssue = { field: 'debit' | 'credit' | 'both'; error: string }
export type JournalLineIssue = AmountIssue | { field: 'taxId'; error: string }

type StoredJournal = {
  amount: number | null
  journalItems: { type: 'debit' | 'credit'; amount: number | null }[]
}

/** Stored lines include generated VAT. Never apply a rate to them again. */
export function journalTotals({ amount, journalItems }: StoredJournal) {
  if (amount === null) return null

  const totals = { debit: new Decimal(0), credit: new Decimal(0) }

  for (const item of journalItems) {
    if (item.amount === null) return null
    totals[item.type] = totals[item.type].plus(item.amount)
  }

  const balanced = totals.debit.eq(totals.credit)
  const matchesHeader = totals.debit.eq(amount) && totals.credit.eq(amount)

  return { ...totals, balanced, matchesHeader }
}

function amount(value: unknown) {
  if (value === undefined || value === null || value === '') return new Decimal(0)
  if (typeof value !== 'number' && typeof value !== 'string') return null
  if (!/^(?:\d+\.?\d*|\.\d+)$/.test(String(value))) return null

  const decimal = new Decimal(value)

  // The API takes JSON numbers. Do not silently lose cents during conversion.
  return decimal.decimalPlaces() <= 2 && decimal.lte('999999999999.99') && decimal.equals(decimal.toNumber()) ? decimal : null
}

export function validateJournalLine(line: Line): AmountIssue | { debit: Decimal; credit: Decimal } {
  const debit = amount(line.debit)
  const credit = amount(line.credit)

  if (!debit || !credit) {
    return {
      field: !debit ? 'debit' : 'credit',
      error: 'Enter 0 to 999,999,999,999.99 with at most two decimal places.'
    }
  }

  if (debit.gt(0) && credit.gt(0)) return { field: 'both', error: 'Clear either debit or credit.' }
  if (debit.isZero() && credit.isZero()) return { field: 'both', error: 'Enter a positive debit or credit.' }

  return { debit, credit }
}

export function journalVatRate(tax: Tax) {
  const rate = Number(tax.rate)

  return (
    tax.status === 'active' &&
    tax.journalInputVat === true &&
    rate >= 0.01 &&
    rate <= 100 &&
    new Decimal(rate).decimalPlaces() <= 2 &&
    compatibleInputVat(tax.name, rate)
  )
}

export function journalVatBase(line: Line, accounts: Account[]) {
  const result = validateJournalLine(line)

  return (
    !('error' in result) &&
    result.debit.gt(0) &&
    accounts.some(
      account =>
        account.id === line.accountId && account.type === 'expense' && account.is_posting && account.status === 'active'
    )
  )
}

export function journalBalance(lines: Line[], taxes: Tax[], accounts: Account[] = []) {
  let debitSubTotal = new Decimal(0)
  let creditSubTotal = new Decimal(0)
  const grouped = new Map<string, TaxTotal>()

  const errors = lines.map(line => {
    const result = validateJournalLine(line)

    if ('error' in result) return result

    const { debit, credit } = result
    const tax = line.taxId ? taxes.find(t => t.id === line.taxId) : undefined

    debitSubTotal = debitSubTotal.plus(debit)
    creditSubTotal = creditSubTotal.plus(credit)

    if (line.taxId) {
      if (!tax || !journalVatRate(tax)) {
        return { field: 'taxId', error: 'Input VAT unavailable. Clear it or select a current rate.' } as const
      }

      if (!journalVatBase(line, accounts)) {
        return { field: 'taxId', error: 'Input VAT requires a positive expense debit.' } as const
      }

      const lineTax = debit.times(tax.rate).div(100).toDecimalPlaces(2, Decimal.ROUND_HALF_UP)

      if (lineTax.isZero()) return
      const total = grouped.get(tax.id) ?? { ...tax, debit: new Decimal(0), credit: new Decimal(0) }

      total.debit = total.debit.plus(lineTax)
      grouped.set(tax.id, total)
    }
  })

  const taxTotals = Array.from(grouped.values())
  const debit = taxTotals.reduce((sum, t) => sum.plus(t.debit), debitSubTotal)
  const credit = taxTotals.reduce((sum, t) => sum.plus(t.credit), creditSubTotal)

  return {
    errors,
    canSubmit: lines.length >= 2 && !errors.some(Boolean) && debit.gt(0) && debit.lte('999999999999.99') && debit.eq(credit),
    balanceDifference: debit.minus(credit).abs().toNumber(),
    debitSubTotal: debitSubTotal.toNumber(),
    creditSubTotal: creditSubTotal.toNumber(),
    debitTotalWithTax: debit.toNumber(),
    creditTotalWithTax: credit.toNumber(),
    taxTotals: taxTotals.map(t => ({ ...t, debit: t.debit.toNumber(), credit: t.credit.toNumber() }))
  }
}
