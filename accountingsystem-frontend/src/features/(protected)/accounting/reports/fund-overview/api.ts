import { z } from 'zod'

import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'
import { ReportChangedError } from '../report-request'
import { requireVersion, verifiedFile, versioned } from '../report-version'

export type Filters = { date_from: string; date_to: string }
export type Scope = 'opening' | 'period' | 'closing'
export type PositionField = 'opening' | 'change' | 'closing' | 'operating' | 'other'

const amount = z.string().regex(/^-?\d+\.\d{2}$/)

const account = z.object({
  id: z.string(),
  code: z.string(),
  name: z.string(),
  type: z.string(),
  opening: amount,
  period: amount,
  closing: amount
})

const totals = z.object({
  opening: amount,
  operating: amount,
  other: amount,
  change: amount,
  closing: amount,
  assets: amount,
  liabilities: amount,
  income: amount,
  expenses: amount,
  difference: amount
})

const fund = totals.extend({
  id: z.string(),
  name: z.string(),
  status: z.string(),
  accounts: z.array(account),
  issues: z.array(z.string())
})

const overview = z.object({
  incomplete: z.boolean(),
  companyId: z.string(),
  currency: z.string(),
  issues: z.array(z.string()),
  funds: z.array(fund),
  totals,
  unassigned: fund.nullable()
})

const lines = z.object({
  total: z.number().int().nonnegative(),
  data: z.array(
    z.object({
      entryId: z.string().uuid(),
      lineId: z.string().uuid(),
      date: z.string(),
      journalNumber: z.string(),
      debit: amount,
      credit: amount
    })
  )
})

export type FundAccount = z.infer<typeof account>
export type Fund = z.infer<typeof fund>
export type Overview = z.infer<typeof overview>

const path = '/api/v1/fund-overview'
const period = ({ date_from, date_to }: Filters) => ({ date_from, date_to })

function headers(companyId: string, version?: string) {
  if (!companyId.trim()) throw new Error('Select a company first.')

  return { 'X-Company-ID': companyId, ...(version && { 'X-Report-Version': version }) }
}

// Format decimal text directly so a large consolidated balance never loses a cent.
export function money(value: string) {
  const [whole, fraction] = value.split('.')

  return `${whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',')}.${fraction}`
}

export async function fetchOverview(companyId: string, filters: Filters, signal?: AbortSignal) {
  const response = await laravelBrowserClient.get(path, {
    headers: headers(companyId),
    signal,
    params: period(filters)
  })

  const snapshot = versioned(response)
  const data = overview.parse(snapshot.data)

  if (data.companyId !== companyId) throw new ReportChangedError('Company changed. Generate the report again.')

  data.currency = snapshot.currencyCode ?? 'Ledger units'
  data.issues = data.issues.filter(issue => issue !== snapshot.currencyReview)

  return { ...snapshot, data }
}

export async function downloadOverview(companyId: string, filters: Filters, version: string, signal?: AbortSignal) {
  const response = await laravelBrowserClient.get<Blob>(`${path}/download`, {
    headers: headers(companyId, requireVersion(version)),
    signal,
    params: period(filters),
    responseType: 'blob'
  })

  const blob = verifiedFile(response, version)

  if (blob.type.split(';')[0] !== 'text/csv') throw new Error('Invalid fund position file')

  return { blob, filename: `fund-positions-${filters.date_from}-${filters.date_to}.csv` }
}

export async function fetchLines(
  companyId: string,
  filters: Filters,
  version: string,
  fundId: string,
  accountId: string,
  scope: Scope,
  page: number,
  signal?: AbortSignal
) {
  const response = await laravelBrowserClient.get(`${path}/lines`, {
    headers: headers(companyId, requireVersion(version)),
    signal,
    params: { ...period(filters), fund_id: fundId, account_id: accountId, scope, page }
  })

  const snapshot = versioned(response)

  if (snapshot.version !== version) throw new ReportChangedError('Unexpected fund report version')

  return lines.parse(snapshot.data)
}
