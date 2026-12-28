import type { AccountTreeNode } from '@/features/(protected)/accounting/setup/chart-of-accounts/model/accounts.types'
import { groupAccounts } from '@/utils/journal-entries/groupAccounts'

// The reporting tree is intentionally not filtered by status: historical postings still count.
export function reportAccounts(nodes: AccountTreeNode[]) {
  return groupAccounts(nodes).map(account =>
    account.status === 'inactive' ? { ...account, name: `${account.name} (inactive)` } : account
  )
}
