import type Decimal from 'decimal.js'
import {
  Alert,
  Stack,
  Table,
  TableBody,
  TableCell,
  TableContainer,
  TableFooter,
  TableHead,
  TableRow,
  Typography
} from '@mui/material'

import type { JournalEntryColumn } from '@/features/(protected)/accounting/transactions/journal-entries/model/journal-entries.types'
import { journalTotals } from '@/features/(protected)/accounting/transactions/journal-entries/model/journal-balance'
import { currencyFormatter } from '@/utils/journal-entries/currencyFormatter'
import { LedgerUnits } from '@components/app/Accounting/LedgerUnits'

type Ledger = Pick<JournalEntryColumn, 'amount' | 'journalItems'>

function formatTotal(value?: Decimal) {
  return value ? currencyFormatter.format(value) : 'Unavailable'
}

function formatAmount(value: number | null) {
  return value === null ? 'Unavailable' : currencyFormatter.format(value)
}

export function journalTaxLabel(name?: string | null, rate?: number | null) {
  const label = name?.trim() ?? ''

  if (rate == null) return label || '—'
  if (!label) return `${rate}%`

  const percentages = label.matchAll(/(?:^|[^\d.])(\d+(?:\.\d+)?)\s*%/g)

  for (const [, value] of percentages) {
    if (Number(value) === rate) return label
  }

  return `${label} ${rate}%`
}

export default function JournalEntryLines({ entry }: { entry: Ledger }) {
  const totals = journalTotals(entry)

  return (
    <Stack spacing={2}>
      <Typography>Stored journal amount: {formatAmount(entry.amount)}</Typography>
      <Typography variant='body2'><LedgerUnits /></Typography>
      {!totals && <Alert severity='warning'>Amount needs review. Verify the original journal amounts before relying on this entry.</Alert>}
      {totals && !totals.matchesHeader && (
        <Alert severity='warning'>
          {!totals.balanced && 'Debits and credits are out of balance. '}
          The line totals do not match the stored journal amount. Review the entry before posting or relying on it.
        </Alert>
      )}
      <TableContainer tabIndex={0} role='region' aria-label='Scroll journal lines'>
        <Table size='small' aria-label='Journal lines' sx={{ minWidth: 640, fontVariantNumeric: 'tabular-nums' }}>
          <TableHead>
            <TableRow>
              <TableCell scope='col'>Account</TableCell>
              <TableCell scope='col'>Description</TableCell>
              <TableCell scope='col'>Tax</TableCell>
              <TableCell scope='col' align='right'>
                Debit
              </TableCell>
              <TableCell scope='col' align='right'>
                Credit
              </TableCell>
            </TableRow>
          </TableHead>
          <TableBody>
            {entry.journalItems.map((item, index) => (
              <TableRow key={`${index}-${item.accountCode}`}>
                <TableCell component='th' scope='row'>
                  {item.accountCode} · {item.accountName}
                  {item.isGeneratedInputVat && <Typography variant='body2'>Generated input VAT</Typography>}
                  {item.isGeneratedInputVat === null && <Typography variant='body2'>Line origin unknown</Typography>}
                </TableCell>
                <TableCell>{item.description || '—'}</TableCell>
                <TableCell>{journalTaxLabel(item.taxName, item.taxRate)}</TableCell>
                <TableCell align='right'>
                  {item.type === 'debit' ? formatAmount(item.amount) : '—'}
                </TableCell>
                <TableCell align='right'>
                  {item.type === 'credit' ? formatAmount(item.amount) : '—'}
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
          <TableFooter>
            <TableRow>
              <TableCell component='th' scope='row' colSpan={3}>
                Total
              </TableCell>
              <TableCell align='right'>{formatTotal(totals?.debit)}</TableCell>
              <TableCell align='right'>{formatTotal(totals?.credit)}</TableCell>
            </TableRow>
          </TableFooter>
        </Table>
      </TableContainer>
    </Stack>
  )
}
