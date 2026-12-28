'use client'

import { createContext, useContext, type ReactNode } from 'react'

import Link from 'next/link'

import { Alert, Typography } from '@mui/material'
import { useQuery } from '@tanstack/react-query'
import { z } from 'zod'

import { unconfirmedCurrency } from '@/features/(protected)/accounting/reports/report-version'
import { ledgerCurrencyKey } from '@/features/(protected)/accounting/setup/ledger-currency/api'
import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'
import { companyRequest } from '@/lib/axios/company-request'

const summary = z.object({
  company_id: z.string(),
  status: z.enum(['confirmed', 'unconfirmed']),
  code: z.literal('PHP').nullable(),
  can_confirm: z.boolean()
}).refine(value => (value.status === 'confirmed') === (value.code === 'PHP'))

const CurrencyContext = createContext<z.infer<typeof summary> | undefined>(undefined)

async function fetchSummary(companyId: string, signal: AbortSignal) {
  const response = await laravelBrowserClient.get('/api/v1/accounting/ledger-currency?summary=1', companyRequest(companyId, signal))
  const ledger = summary.parse(response.data.data)

  if (ledger.company_id !== companyId) throw new Error('Ledger company mismatch.')

  return ledger
}

export function LedgerCurrencyProvider({ companyId, children }: { companyId: string; children: ReactNode }) {
  const { canAny } = useCurrentTenantAccess()

  const result = useQuery({
    queryKey: [...ledgerCurrencyKey(companyId), 'summary'],
    queryFn: ({ signal }) => fetchSummary(companyId, signal),
    enabled: canAny(['accounting.read', 'journal.read']),
    refetchOnWindowFocus: true,
    retry: false
  })

  return <CurrencyContext.Provider value={result.isSuccess ? result.data : undefined}>{children}</CurrencyContext.Provider>
}

function ReviewLink() {
  const ledger = useContext(CurrencyContext)

  if (!ledger?.can_confirm || ledger.status !== 'unconfirmed') return null

  return (
    <Typography component='span' variant='inherit' sx={{ displayPrint: 'none' }}>
      {' '}<Link href='/accounting/setup/ledger-currency' style={{ textDecoration: 'underline', color: 'inherit' }}>
        Review ledger currency
      </Link>
    </Typography>
  )
}

export function LedgerUnits({ editing = false }: { editing?: boolean }) {
  const ledger = useContext(CurrencyContext)

  if (!ledger) return <>Ledger units · Currency status unavailable</>
  if (ledger?.status === 'confirmed') return <>Amounts in PHP (₱)</>

  return <>{unconfirmedCurrency}{!editing && <ReviewLink />}</>
}

// Reports must keep the denomination captured with the submitted figures,
// even after another tab confirms the company's currency.
export function CurrencyReview({ message, code }: { message?: string; code?: 'PHP' | null }) {
  if (code === 'PHP') return <Typography variant='body2' sx={{ mb: 3, displayPrint: 'block' }}>Amounts in PHP (₱)</Typography>

  return (
    <Alert severity='warning' sx={{ mb: 4, breakInside: 'avoid', '@media print': { color: '#111827' } }}>
      {message ?? unconfirmedCurrency}<ReviewLink />
    </Alert>
  )
}
