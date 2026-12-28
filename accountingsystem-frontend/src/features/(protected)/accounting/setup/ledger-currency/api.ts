import type { QueryClient } from '@tanstack/react-query'
import { z } from 'zod'

import { invalidateAccountingPostings } from '@/features/(protected)/accounting/shared/invalidate-postings'
import { browserSession, type AccountingIdentity } from '@/lib/axios/accounting-session'
import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'
import { companyRequest } from '@/lib/axios/company-request'
import { zUuid } from '@/lib/schemas/uuid'

const endpoint = '/api/v1/accounting/ledger-currency'

const ledgerSchema = z.object({
  company_id: zUuid(),
  company_name: z.string().trim().min(1),
  status: z.enum(['confirmed', 'unconfirmed']),
  code: z.literal('PHP').nullable(),
  can_confirm: z.boolean(),
  version: z.string().min(1).regex(/^\S+$/),
  entry_count: z.number().int().nonnegative(),
  first_date: z.iso.date().nullable(),
  last_date: z.iso.date().nullable(),
  requires_review: z.boolean()
}).refine(ledger => (ledger.status === 'confirmed') === (ledger.code === 'PHP'))

export type LedgerCurrency = z.infer<typeof ledgerSchema>
export type LedgerReview = { confirmed: boolean; qualified_review: boolean }

export function ledgerCurrencyKey(companyId: string) {
  return ['ledgerCurrency', companyId] as const
}

export function refreshConfirmedLedger(client: QueryClient, saved: LedgerCurrency) {
  const queryKey = ledgerCurrencyKey(saved.company_id)

  // Cancel pre-confirmation reads (including the summary) before replacing the reviewed snapshot.
  void client.cancelQueries({ queryKey })
  client.setQueryData(queryKey, saved)
  void client.invalidateQueries({ queryKey: [...queryKey, 'summary'] })
  void invalidateAccountingPostings(client, saved.company_id)
}

function parseLedger(response: unknown, companyId: string) {
  const { data } = z.object({ data: ledgerSchema }).parse(response)

  if (data.company_id !== companyId) throw new Error('Ledger company mismatch.')

  return data
}

export async function fetchLedgerCurrency(companyId: string, signal?: AbortSignal) {
  const response = await laravelBrowserClient.get(endpoint, companyRequest(companyId, signal))

  return parseLedger(response.data, companyId)
}

export function hasLedgerCoverage({ entry_count, first_date, last_date }: LedgerCurrency) {
  if (!entry_count) return first_date === null && last_date === null

  return !!first_date && !!last_date && first_date <= last_date
}

export function requiresAccountant(ledger: LedgerCurrency) {
  return ledger.requires_review || ledger.entry_count > 0
}

export async function confirmLedgerCurrency(identity: AccountingIdentity, ledger: LedgerCurrency, review: LedgerReview) {
  const session = browserSession()

  if (!session || session.blocked || session.actorId !== identity.actorId || session.companyId !== identity.companyId) {
    throw new Error('Reload to verify your company and account.')
  }

  if (ledger.company_id !== identity.companyId || !ledger.can_confirm || ledger.status !== 'unconfirmed') {
    throw new Error('Ledger confirmation unavailable.')
  }

  if (!hasLedgerCoverage(ledger) || review.confirmed !== true || (requiresAccountant(ledger) && review.qualified_review !== true)) {
    throw new Error('Complete the ledger review before confirming.')
  }

  const { headers } = companyRequest(identity.companyId)
  const body = { code: 'PHP', confirmed: true, qualified_review: review.qualified_review }

  const response = await laravelBrowserClient.patch(endpoint, body, {
    headers: { ...headers, 'X-Ledger-Version': ledger.version }
  })

  const saved = parseLedger(response.data, identity.companyId)

  if (saved.status !== 'confirmed') throw new Error('Ledger currency was not confirmed.')

  return saved
}
