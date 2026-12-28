import { Box, Stack, Typography } from '@mui/material'
import type { Decimal } from 'decimal.js'

import { formatReportMoney, ReportDecimal, type ReportTransaction } from '@/features/(protected)/accounting/reports/report-money'

type TAccountsViewProps = {
  totals: { debit: Decimal; credit: Decimal }
  transactionData: ReportTransaction[]
}

const sides = [
  { key: 'debit', title: 'Debit', totalLabel: 'Total debits' },
  { key: 'credit', title: 'Credit', totalLabel: 'Total credits' }
] as const

function TAccountsView({ totals, transactionData }: TAccountsViewProps) {
  return (
    <Box sx={{ display: 'grid', gridTemplateColumns: 'repeat(2, minmax(0, 1fr))' }}>
      {sides.map(({ key, title, totalLabel }) => {
        const entries = transactionData.filter(transaction => !new ReportDecimal(transaction[key]).isZero())

        return (
          <Box
            key={key}
            component='section'
            aria-label={title}
            sx={{
              display: 'grid',
              gridTemplateRows: 'auto 1fr auto',
              minWidth: 0,
              '&:first-of-type': { borderInlineEnd: 1, borderColor: 'divider' }
            }}
          >
            <Typography
              component='h3'
              variant='subtitle2'
              sx={{ px: 3, py: 2, fontWeight: 700, bgcolor: 'action.hover', borderBottom: 1, borderColor: 'divider' }}
            >
              {title}
            </Typography>
            <Stack component='ul' sx={{ listStyle: 'none', p: 0, m: 0 }}>
              {entries.length === 0 ? (
                <Typography component='li' variant='body2' color='text.secondary' sx={{ p: 3 }}>
                  No {key} entries
                </Typography>
              ) : entries.map(transaction => (
                <Stack
                  component='li'
                  key={transaction.lineId ?? transaction.id}
                  direction={{ xs: 'column', md: 'row' }}
                  justifyContent='space-between'
                  alignItems={{ md: 'flex-start' }}
                  gap={1}
                  sx={{ p: 3, '&:not(:last-of-type)': { borderBottom: 1, borderColor: 'divider' } }}
                >
                  <Box sx={{ minWidth: 0, overflowWrap: 'anywhere' }}>
                    <Typography variant='body2'>{transaction.description || '—'}</Typography>
                    <Typography variant='caption' color='text.secondary'>{transaction.journalNumber}</Typography>
                  </Box>
                  <Typography variant='body2' sx={{ fontWeight: 600, fontVariantNumeric: 'tabular-nums', whiteSpace: 'nowrap' }}>
                    {formatReportMoney(transaction[key])}
                  </Typography>
                </Stack>
              ))}
            </Stack>
            <Stack
              direction={{ xs: 'column', md: 'row' }}
              justifyContent='space-between'
              gap={0.5}
              sx={{ p: 3, bgcolor: 'action.selected', borderTop: 1, borderColor: 'divider' }}
            >
              <Typography variant='body2' fontWeight={700}>{totalLabel}</Typography>
              <Typography variant='body2' sx={{ fontWeight: 700, fontVariantNumeric: 'tabular-nums' }}>
                {formatReportMoney(totals[key])}
              </Typography>
            </Stack>
          </Box>
        )
      })}
    </Box>
  )
}

export default TAccountsView
