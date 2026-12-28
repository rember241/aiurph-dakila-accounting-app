import type { QueryClient, QueryFilters } from '@tanstack/react-query'

// Refresh only company-bound readers, never unrelated session or role data.
const reportKeys = new Set([
  'accountingDashboard',
  'fund-sources',
  'fundOverview',
  'generalLedger',
  'trialBalance',
  'incomeStatement',
  'balanceSheet',
  'cashFlow'
])

const postingQueryKeys = new Set([
  ...reportKeys,
  'journalEntries',
  'journalNumbers',
  'accounts',
  'taxes',
  'period-management'
])

const channels = new WeakMap<QueryClient, BroadcastChannel>()

// Other tabs only receive a refresh signal. No transaction, user or company
// identifiers leave this client, and each tab rechecks its own permissions.
export function listenForPostings(client: QueryClient) {
  if (typeof BroadcastChannel === 'undefined') return
  let channel: BroadcastChannel

  try {
    channel = new BroadcastChannel('dakila:accounting')
  } catch {
    // Storage partition policies can block this API. Reports also refresh on focus.
    return
  }

  channels.set(client, channel)

  channel.onmessage = event => {
    if (event.data === 'posted') void refreshPostings(client, reportKeys)
  }

  return () => {
    channels.delete(client)
    channel.close()
  }
}

export async function invalidateAccountingPostings(client: QueryClient, companyId: string) {
  if (!companyId) return
  channels.get(client)?.postMessage('posted')

  await refreshPostings(client, postingQueryKeys, companyId)
}

async function refreshPostings(client: QueryClient, keys: Set<string>, companyId?: string) {
  const filters: QueryFilters = {
    predicate: ({ queryKey: [resource, company, view] }) =>
      (companyId === undefined || company === companyId) && typeof resource === 'string' &&
      (keys.has(resource) || (companyId === undefined && resource === 'ledgerCurrency' && view === 'summary'))
  }

  // Invalidation alone reuses an unfinished first fetch. Its response may
  // predate the posting and would otherwise count as a fresh statement.
  // TanStack aborts synchronously. Start the replacement read in the same turn
  // so a pending file cannot be released between cancellation and invalidation.
  const cancelled = client.cancelQueries(filters)

  await Promise.all([cancelled, client.invalidateQueries(filters)])
}
