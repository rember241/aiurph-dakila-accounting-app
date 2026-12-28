import Link from 'next/link'

import { Box, Button, Stack, Typography } from '@mui/material'

import type { AccountColumn } from '@/features/(protected)/accounting/setup/chart-of-accounts/model/accounts.types'

export default function AccountDetails({ account }: { account: AccountColumn | null }) {
  if (!account) return null

  const fields = [
    ['Account code', account.code],
    ['Account name', account.name],
    ['Status', account.status === 'active' ? 'Active' : 'Inactive'],
    ['Account type', account.account_type_name ?? account.type],
    ['Detail type', account.detail_type_name],
    ['Normal balance', account.normal_balance === 'credit' ? 'Credit' : 'Debit'],
    ['Posting', account.is_posting ? 'Posting account' : 'Group account'],
    ['Description', account.description]
  ]

  return (
    <Stack spacing={4} sx={{ overflowWrap: 'anywhere' }}>
      <Box component='dl' sx={{ m: 0 }}>
        {fields.map(([label, value]) => (
          <Stack key={label} direction={{ xs: 'column', sm: 'row' }} gap={1} mb={2}>
            <Typography component='dt' color='text.secondary' sx={{ minWidth: 140 }}>
              {label}
            </Typography>
            <Typography component='dd' sx={{ m: 0, minWidth: 0 }}>
              {value || '—'}
            </Typography>
          </Stack>
        ))}
      </Box>
      {account.is_posting && (
        <Button
          component={Link}
          href={`/accounting/books/ledger?account=${encodeURIComponent(account.id)}`}
          prefetch={false}
          variant='outlined'
          sx={{ alignSelf: 'flex-start' }}
        >
          View in General Ledger
        </Button>
      )}
    </Stack>
  )
}
