import type { QueryClient } from '@tanstack/react-query'
import type { InternalAxiosRequestConfig } from 'axios'

export type AccountingIdentity = { actorId: number; companyId: string }
type Binding = AccountingIdentity & { client: QueryClient; blocked: boolean }

// Bind the first server-rendered accounting workspace to this document. A
// different tab may replace the cookies, but may not change this binding.
const bindings = new WeakMap<Window, Binding>()

export const ACCOUNTING_SESSION_CHANGED = 'dakila:accounting-session-changed'

export function browserSession() {
  return typeof window === 'undefined' ? undefined : bindings.get(window)
}

export function blockAccountingSession() {
  const session = browserSession()

  if (!session || session.blocked) return
  session.blocked = true
  window.dispatchEvent(new Event(ACCOUNTING_SESSION_CHANGED))
}

export function bindAccountingSession(identity: AccountingIdentity, client: QueryClient) {
  const current = browserSession()

  if (!current) {
    bindings.set(window, { ...identity, client, blocked: false })
  } else if (
    current.client !== client ||
    current.actorId !== identity.actorId ||
    current.companyId !== identity.companyId
  ) {
    blockAccountingSession()
  }
}

// Only Accounting supplies this assertion. Leave anonymous requests,
// onboarding, roles and the existing login/session recovery flow alone.
export function assertAccountingRequest({ headers }: InternalAxiosRequestConfig) {
  if (!headers.has('X-Company-ID')) return
  const session = browserSession()

  if (!session) return
  const actor = String(session.actorId)

  if (
    headers.get('X-Company-ID') !== session.companyId ||
    (headers.has('X-Actor-ID') && headers.get('X-Actor-ID') !== actor)
  ) {
    blockAccountingSession()
  }

  if (session.blocked) throw new Error('Your account or company changed. Reload before continuing.')

  headers.set('X-Actor-ID', actor)
  headers.set('X-Browser-Session', '1')
}
