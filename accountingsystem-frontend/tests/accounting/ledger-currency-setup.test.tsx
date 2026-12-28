import assert from 'node:assert/strict'
import test from 'node:test'

import { QueryClient } from '@tanstack/react-query'
import { AxiosError } from 'axios'
import { renderToStaticMarkup } from 'react-dom/server'

import { filterHorizontalMenuByAccess, filterVerticalMenuByAccess } from '@/data/navigation/filterMenuByAccess'
import horizontalMenu from '@/data/navigation/horizontalMenuData'
import verticalMenu from '@/data/navigation/verticalMenuData'
import {
  confirmLedgerCurrency,
  fetchLedgerCurrency,
  ledgerCurrencyKey,
  refreshConfirmedLedger,
  type LedgerCurrency
} from '@/features/(protected)/accounting/setup/ledger-currency/api'
import { createEmptyCurrentTenantAccessState } from '@/features/auth/access/model/access.schema'
import { handleNavSearchRoute } from '@/features/navigation/server/nav-search-route'
import { bindAccountingSession } from '@/lib/axios/accounting-session'
import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'
import { LedgerCurrencyDetails } from '@/views/(protected)/accounting/setup/ledger-currency/LedgerCurrencyPage'

const companyId = '8d5e8894-740c-42a0-8f1a-194a3c46388e'
const otherCompany = 'a2560415-f0bf-4b74-86ad-a9613bef109b'
const identity = { companyId, actorId: 42 }

const ledger: LedgerCurrency = {
  company_id: companyId,
  company_name: 'Example Cooperative',
  status: 'unconfirmed',
  code: null,
  can_confirm: true,
  version: 'a'.repeat(64),
  entry_count: 2,
  first_date: '2025-01-01',
  last_date: '2026-12-28',
  requires_review: true
}

const empty = { ...ledger, entry_count: 0, first_date: null, last_date: null, requires_review: false }

const confirmed: LedgerCurrency = {
  ...ledger, status: 'confirmed', code: 'PHP', version: 'b'.repeat(64), can_confirm: false
}

function render(data: LedgerCurrency, error: Error | null = null) {
  return renderToStaticMarkup(
    <LedgerCurrencyDetails ledger={data} error={error} onConfirm={() => {}} pending={false} reload={() => {}} />
  )
}

test('both setup menus and currency search require accounting.read, not journal.read', async () => {
  const access = createEmptyCurrentTenantAccessState(companyId)
  const path = '/accounting/setup/ledger-currency'

  for (const ability of ['journal.read', 'accounting.read']) {
    access.data.abilities = [ability]

    for (const menu of [filterVerticalMenuByAccess(verticalMenu(), access), filterHorizontalMenuByAccess(horizontalMenu(), access)]) {
      assert.equal(JSON.stringify(menu).includes(path), ability === 'accounting.read')
    }
  }

  const { results } = await handleNavSearchRoute(new Request('https://example.test/api/nav-search?q=peso')).json()

  assert.equal(results[0].href, path)
  assert.deepEqual(results[0].requiredAbilities, ['accounting.read'])
})

test('readers and confirmed companies see the status without controls', () => {
  const reader = render({ ...ledger, can_confirm: false })

  assert.match(reader, /Example Cooperative/)
  assert.match(reader, /without conversion/)
  assert.match(reader, /Only the company owner/)
  assert.doesNotMatch(reader, /<input|<button|Philippine peso/)
  const saved = render(confirmed)

  assert.match(saved, /Ledger currency confirmed: Philippine peso/)
  assert.doesNotMatch(saved, /<input|<button|without conversion/)
})

test('owners see coverage and unchecked declarations; missing history or a conflict blocks confirmation', () => {
  const existing = render(ledger)

  assert.match(existing, /2 journal entries · 2025-01-01 to 2026-12-28/)
  assert.match(existing, /opening balances, historical entries and comparative periods/)
  assert.match(existing, /qualified accountant/)
  assert.match(existing, /Leave unconfirmed/)
  assert.equal(existing.match(/type="checkbox"/g)?.length, 2)
  assert.doesNotMatch(existing, /checked=""/)
  assert.match(existing, /<button[^>]*disabled=""[^>]*type="submit"|<button[^>]*type="submit"[^>]*disabled=""/)
  const fresh = render(empty)

  assert.match(fresh, /0 journal entries/)
  assert.equal(fresh.match(/type="checkbox"/g)?.length, 1)
  const missing = render({ ...ledger, first_date: null })

  assert.match(missing, /Dates unavailable/)
  assert.doesNotMatch(missing, /<input|Confirm PHP/)
  const stale = render(ledger, Object.assign(new AxiosError('Conflict'), { response: { status: 409 } }))

  assert.match(stale, /ledger changed during your review/)
  assert.match(stale, /Reload ledger/)
  assert.doesNotMatch(stale, /<input|Confirm PHP/)
})

test('confirmation replaces the review snapshot and invalidates summary and reports only for that company', () => {
  const client = new QueryClient()

  for (const id of [companyId, otherCompany]) {
    client.setQueryData(ledgerCurrencyKey(id), { ...ledger, company_id: id })
    client.setQueryData([...ledgerCurrencyKey(id), 'summary'], { status: 'unconfirmed' })
    client.setQueryData(['trialBalance', id], { version: 'old' })
  }

  refreshConfirmedLedger(client, confirmed)
  assert.deepEqual(client.getQueryData(ledgerCurrencyKey(companyId)), confirmed)
  assert.equal(client.getQueryState(ledgerCurrencyKey(companyId))?.isInvalidated, false)

  for (const id of [companyId, otherCompany]) {
    assert.equal(client.getQueryState([...ledgerCurrencyKey(id), 'summary'])?.isInvalidated, id === companyId)
    assert.equal(client.getQueryState(['trialBalance', id])?.isInvalidated, id === companyId)
  }

  client.clear()
})

test('currency requests bind company, actor and reviewed version; fail closed on incomplete evidence and stale writes', async t => {
  const original = laravelBrowserClient.defaults.adapter
  const descriptor = Object.getOwnPropertyDescriptor(globalThis, 'window')

  Object.defineProperty(globalThis, 'window', { configurable: true, value: new EventTarget() })
  bindAccountingSession(identity, new QueryClient())
  t.after(() => {
    laravelBrowserClient.defaults.adapter = original
    if (descriptor) Object.defineProperty(globalThis, 'window', descriptor)
    else Reflect.deleteProperty(globalThis, 'window')
  })

  const { signal } = new AbortController()
  let result: unknown = ledger
  let writes = 0

  assert.notDeepEqual(ledgerCurrencyKey(companyId), ledgerCurrencyKey(otherCompany))

  laravelBrowserClient.defaults.adapter = async config => {
    assert.equal(config.url, '/api/v1/accounting/ledger-currency')
    assert.equal(config.headers.get('X-Actor-ID'), '42')
    assert.equal(config.headers.get('X-Company-ID'), companyId)
    const response = { config, data: { data: result }, status: 200, statusText: 'OK', headers: {} }

    if (config.method === 'get') {
      assert.equal(config.signal, signal)

      return response
    }

    writes++
    assert.equal(config.method, 'patch')
    assert.equal(config.headers.get('X-Ledger-Version'), ledger.version)
    assert.deepEqual(JSON.parse(config.data), { code: 'PHP', confirmed: true, qualified_review: writes !== 2 })
    if (writes > 2) throw new AxiosError('Stale', undefined, config, undefined, { ...response, status: 409 })

    return { ...response, data: { data: confirmed } }
  }

  const current = await fetchLedgerCurrency(companyId, signal)

  assert.deepEqual(current, ledger)

  for (result of [{ ...ledger, company_id: otherCompany }, { ...confirmed, code: null }, { ...ledger, requires_review: undefined }]) {
    await assert.rejects(fetchLedgerCurrency(companyId, signal))
  }

  const review = { confirmed: true, qualified_review: true }
  const unreviewed = { confirmed: true, qualified_review: false }

  await assert.rejects(confirmLedgerCurrency({ ...identity, actorId: 43 }, current, review))
  await assert.rejects(confirmLedgerCurrency(identity, { ...current, company_id: otherCompany }, review))
  await assert.rejects(confirmLedgerCurrency(identity, { ...current, can_confirm: false }, review))
  await assert.rejects(confirmLedgerCurrency(identity, { ...current, first_date: null }, review))
  await assert.rejects(confirmLedgerCurrency(identity, confirmed, review))
  await assert.rejects(confirmLedgerCurrency(identity, empty, { ...review, confirmed: false }))
  await assert.rejects(confirmLedgerCurrency(identity, current, unreviewed))
  await assert.rejects(confirmLedgerCurrency(identity, { ...current, requires_review: false }, unreviewed))
  assert.equal(writes, 0)
  assert.deepEqual(await confirmLedgerCurrency(identity, current, review), confirmed)
  assert.deepEqual(await confirmLedgerCurrency(identity, empty, unreviewed), confirmed)
  await assert.rejects(confirmLedgerCurrency(identity, current, review), /Stale/)
  assert.equal(writes, 3)
})
