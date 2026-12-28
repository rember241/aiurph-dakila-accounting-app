import { hashKey } from '@tanstack/react-query'
import { isAxiosError } from 'axios'

import { companyRequest } from '@/lib/axios/company-request'
import { FinancialReplay, replayUnavailable } from '@/lib/axios/financial-replay'

export type FinancialRequest = {
  financialReplay?: FinancialReplay
  headers: { 'X-Company-ID': string; 'X-Actor-ID': string; 'Idempotency-Key': string }
}

type Scope = { companyId: string; actorId: number; operation: string }
type RetryStorage = Pick<Storage, 'getItem' | 'setItem' | 'removeItem'>

export class UnconfirmedWrite extends Error {
  constructor(cause: unknown, recorded = false) {
    super(
      recorded
        ? 'The original transaction was recorded, but its result cannot be retrieved. Check your records or contact an administrator. Do not resubmit it as a new transaction.'
        : 'The server did not confirm this transaction. Check the register before changing details. Retry with the same details in this tab.',
      recorded ? undefined : { cause }
    )
  }
}

function tabStorage() {
  try {
    return typeof window === 'undefined' ? undefined : window.sessionStorage
  } catch {
    return undefined
  }
}

function rejected(error: unknown) {
  const status = isAxiosError(error)
    ? error.response?.status
    : error && typeof error === 'object' && 'status' in error
      ? error.status
      : undefined

  return typeof status === 'number' && status >= 400 && status < 500 && status !== 408
}

/** One tab retains only a digest and a random key until the result is confirmed. */
export class FinancialCommands {
  private readonly active = new Map<string, Promise<unknown>>()
  private readonly pending = new Map<string, string>()

  constructor(private readonly storage: RetryStorage | undefined = tabStorage()) {}

  run<T>(scope: Scope, input: unknown, send: (request: FinancialRequest) => Promise<T>): Promise<T> {
    if (!scope.companyId || !Number.isSafeInteger(scope.actorId) || scope.actorId < 1) {
      return Promise.reject(new Error('Confirm the active company and sign in again.'))
    }

    // Deduplicate synchronously, before digest() or the first network request can yield.
    const identity = hashKey([scope, input])
    const current = this.active.get(identity)

    if (current) return current as Promise<T>

    const result = this.submit(scope, identity, send).finally(() => this.active.delete(identity))

    this.active.set(identity, result)

    return result
  }

  private async submit<T>(scope: Scope, identity: string, send: (request: FinancialRequest) => Promise<T>) {
    const { headers } = companyRequest(scope.companyId)

    if (!globalThis.crypto?.subtle || !globalThis.crypto.randomUUID) {
      throw new Error('Open the application over HTTPS to submit a financial transaction.')
    }

    const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(identity))
    const slot = `dakila:command:${Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2, '0')).join('')}`
    let existing = this.pending.get(slot)

    try {
      existing ??= this.storage?.getItem(slot) ?? undefined
    } catch {
      // Tab storage may be disabled.
    }

    const key = existing ?? crypto.randomUUID()

    try {
      this.storage?.setItem(slot, key)
    } catch {
      // Blocked tab storage still allows a same-page explicit retry.
    }

    this.pending.set(slot, key)
    const financialReplay = new FinancialReplay()

    try {
      const result = await send({
        financialReplay,
        headers: { ...headers, 'X-Actor-ID': String(scope.actorId), 'Idempotency-Key': key }
      })

      this.forget(slot)

      return result
    } catch (error) {
      if (financialReplay.unavailable || replayUnavailable(error)) throw new UnconfirmedWrite(error, true)
      if (!rejected(error)) throw new UnconfirmedWrite(error)

      // A retry refused before replay (e.g. lost permission) cannot settle the original outcome.
      if (!existing) this.forget(slot)
      throw error
    }
  }

  private forget(slot: string) {
    this.pending.delete(slot)

    try {
      this.storage?.removeItem(slot)
    } catch {
      // A storage error must never turn a confirmed posting into a failed one.
    }
  }
}
