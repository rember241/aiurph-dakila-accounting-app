import assert from 'node:assert/strict'
import test from 'node:test'

import { renderToStaticMarkup } from 'react-dom/server'

import type { AccountColumn } from '@/features/(protected)/accounting/setup/chart-of-accounts/model/accounts.types'
import AccountDetails from '@/views/(protected)/accounting/setup/chart-of-accounts/components/AccountDetails'

test('account details link directly to the selected ledger account and omit the link for a group', () => {
  const account: AccountColumn = {
    id: crypto.randomUUID(),
    code: '1100',
    name: 'Operating cash',
    type: 'asset',
    normal_balance: 'debit',
    parent_id: null,
    is_posting: true,
    status: 'active',
    is_contra: false,
    statement_group: 'balance_sheet',
    is_system: false,
    created_at: '2026-01-01',
    updated_at: '2026-01-01'
  }

  // The legacy general-ledger redirect discards search parameters.
  const posting = renderToStaticMarkup(<AccountDetails account={account} />)

  assert.ok(posting.includes(`href="/accounting/books/ledger?account=${account.id}"`))
  assert.match(posting, /Operating cash/)
  assert.doesNotMatch(renderToStaticMarkup(<AccountDetails account={{ ...account, is_posting: false }} />), /href=/)
})
