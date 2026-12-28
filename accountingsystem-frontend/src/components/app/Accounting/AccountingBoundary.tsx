'use client'

import { type ReactNode, useLayoutEffect, useSyncExternalStore } from 'react'

import { Alert, Button, GlobalStyles, LinearProgress } from '@mui/material'
import { useQueryClient } from '@tanstack/react-query'

import { listenForPostings } from '@/features/(protected)/accounting/shared/invalidate-postings'
import { useCurrentTenantAccessQuery } from '@/features/auth/access/api/current-tenant-access.queries'
import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { useMeQuery } from '@/features/auth/api/auth.queries'
import { LedgerCurrencyProvider } from './LedgerUnits'
import {
  ACCOUNTING_SESSION_CHANGED,
  type AccountingIdentity,
  bindAccountingSession,
  browserSession
} from '@/lib/axios/accounting-session'

function subscribe(listener: () => void) {
  window.addEventListener(ACCOUNTING_SESSION_CHANGED, listener)

  return () => window.removeEventListener(ACCOUNTING_SESSION_CHANGED, listener)
}

export default function AccountingBoundary({ identity, children }: { identity: AccountingIdentity; children: ReactNode }) {
  const client = useQueryClient()
  const access = useCurrentTenantAccessQuery(useCurrentTenantAccess().state)
  const me = useMeQuery()
  const user = me.data?.user
  const blocked = useSyncExternalStore(subscribe, () => !!browserSession()?.blocked, () => false)

  // Bind before the query observers subscribe. Keep the binding after unmount:
  // delayed downloads, commands, and cached layouts can outlive this page.
  useLayoutEffect(() => bindAccountingSession(identity, client), [identity, client])
  useLayoutEffect(() => listenForPostings(client), [client])

  if (!blocked && me.isLoading) return <LinearProgress aria-label='Checking accounting access' />

  if (
    blocked || !me.isSuccess || !access.isSuccess || identity.actorId !== user?.id ||
    identity.companyId !== user.company?.id || identity.companyId !== access.data.data.tenantId
  ) {
    return (
      <Alert severity='warning' action={<Button color='inherit' onClick={() => window.location.reload()}>Reload</Button>}>
        Unable to verify this account and company. Reload before continuing.
      </Alert>
    )
  }

  return (
    <>
      <GlobalStyles styles={{
        ':root': { '--primary-action-color': 'color-mix(in srgb, var(--mui-palette-text-primary) 70%, var(--mui-palette-primary-main))' },
        '.MuiAlert-root.MuiAlert-standard, .MuiChip-root.MuiChip-tonal': {
          color: 'var(--mui-palette-text-primary)'
        },
        '[role="region"][tabindex="0"]:focus-visible': {
          outline: '2px solid var(--primary-action-color)', outlineOffset: -2
        }
      }} />
      <LedgerCurrencyProvider companyId={identity.companyId}>{children}</LedgerCurrencyProvider>
    </>
  )
}
