import { useMemo } from 'react'

import {
  Box,
  Button,
  Paper,
  Stack,
  ToggleButton,
  ToggleButtonGroup,
  Typography
} from '@mui/material'

import Decimal from 'decimal.js'

import type { GeneralLedgerAccount } from '@/features/(protected)/accounting/books/general-ledger/model/general-ledger.types'
import { currencyFormatter } from '@/utils/journal-entries/currencyFormatter'

import TableView from './TableView'
import TAccountsView from './TAccountsView'

export type LedgerActivityView = 'transactions' | 't-account'

type LedgerAccountActivityProps = {
  account: GeneralLedgerAccount
  view: LedgerActivityView
  onViewChange: (view: LedgerActivityView) => void
  onOpenDialog?: () => void
}

export default function LedgerAccountActivity({
  account,
  view,
  onViewChange,
  onOpenDialog
}: LedgerAccountActivityProps) {
  const totals = useMemo(
    () => ({ debit: new Decimal(account.debit), credit: new Decimal(account.credit) }),
    [account.debit, account.credit]
  )

  const count = account.transactions.length

  const balances = [
    { label: 'Opening balance', amount: account.openingBalance },
    { label: 'Period debits', amount: account.debit },
    { label: 'Period credits', amount: account.credit },
    { label: 'Ending balance', amount: account.balance, emphasized: true }
  ]

  return (
    <Stack spacing={3}>
      <Box
        component='dl'
        aria-label='Account balances'
        sx={{
          display: 'grid',
          gridTemplateColumns: { xs: 'repeat(2, minmax(0, 1fr))', sm: 'repeat(4, minmax(0, 1fr))' },
          gap: '1px',
          m: 0,
          bgcolor: 'divider',
          border: 1,
          borderColor: 'divider',
          borderRadius: 2,
          overflow: 'hidden'
        }}
      >
        {balances.map(({ label, amount, emphasized }) => (
          <Box key={label} sx={{ bgcolor: 'background.paper', minWidth: 0 }}>
            <Box sx={{ p: { xs: 2.5, sm: 3 }, bgcolor: emphasized ? 'action.selected' : undefined }}>
              <Typography component='dt' variant='caption' color='text.secondary'>{label}</Typography>
              <Typography
                component='dd'
                variant='body1'
                sx={{
                  m: 0,
                  mt: 0.5,
                  color: 'text.primary',
                  fontWeight: emphasized ? 700 : 600,
                  fontVariantNumeric: 'tabular-nums',
                  overflowWrap: 'anywhere'
                }}
              >
                {currencyFormatter.format(amount)}
              </Typography>
            </Box>
          </Box>
        ))}
      </Box>

      <Stack
        direction={{ xs: 'column', md: 'row' }}
        alignItems={{ xs: 'flex-start', md: 'center' }}
        justifyContent='space-between'
        gap={2}
      >
        <Typography variant='body2' color='text.secondary' role='status'>
          {count === 0 ? 'No posted transactions in this date range' : `${count} posted ${count === 1 ? 'transaction' : 'transactions'}`}
        </Typography>
        <Stack direction='row' alignItems='center' flexWrap='wrap' gap={2}>
          <ToggleButtonGroup
            exclusive
            size='small'
            value={view}
            onChange={(_, next: LedgerActivityView | null) => { if (next) onViewChange(next) }}
            aria-label='Account activity view'
            sx={{
              '& .MuiToggleButton-root': { gap: 1.5, textTransform: 'none', whiteSpace: 'nowrap' },
              '& .Mui-selected': { fontWeight: 700 }
            }}
          >
            <ToggleButton value='transactions'>
              <i className='bx-table' aria-hidden='true' /> Transactions
            </ToggleButton>
            <ToggleButton value='t-account'>
              <i className='bx-columns' aria-hidden='true' /> T-account
            </ToggleButton>
          </ToggleButtonGroup>
          {onOpenDialog && (
            <Button
              variant='outlined'
              size='small'
              onClick={onOpenDialog}
              startIcon={<i className='bx-expand-alt' aria-hidden='true' />}
            >
              Open in dialog
            </Button>
          )}
        </Stack>
      </Stack>

      <Paper
        variant='outlined'
        role='region'
        aria-label={view === 'transactions' ? 'Posted transactions' : 'T-account entries'}
        tabIndex={0}
        sx={{
          overflowX: 'auto',
          borderRadius: 2,
          '&:focus-visible': { outline: '2px solid', outlineColor: 'primary.main', outlineOffset: 2 }
        }}
      >
        {view === 'transactions' ? (
          <Box
            sx={{
              minWidth: 600,
              '& .MuiTableCell-root': { px: 3, py: 2 },
              '& .MuiTableCell-head': { bgcolor: 'action.hover', whiteSpace: 'nowrap' },
              '& .MuiTableCell-alignRight': { whiteSpace: 'nowrap', fontVariantNumeric: 'tabular-nums' }
            }}
          >
            <TableView
              totals={totals}
              normalBalance={account.normalBalance}
              openingBalance={account.openingBalance}
              transactionData={account.transactions}
            />
          </Box>
        ) : (
          <TAccountsView totals={totals} transactionData={account.transactions} />
        )}
      </Paper>
    </Stack>
  )
}
