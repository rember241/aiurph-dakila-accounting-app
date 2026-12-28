import { useState } from 'react'

import { Box, Button, Card, CardContent, Skeleton, Stack, Typography } from '@mui/material'

import { formatReportMoney, ReportDecimal } from '@/features/(protected)/accounting/reports/report-money'
import type { RankedAccount } from '../hooks/useAccountingOverview'

type Props = { title: string; period: string; icon: string; rows?: RankedAccount[]; loading: boolean }

const sum = (rows: RankedAccount[]) => rows.reduce((total, row) => total.plus(row.amount), new ReportDecimal(0))
const percent = new Intl.NumberFormat(undefined, { style: 'percent', maximumFractionDigits: 1 })

const sliceColors = [
  '#008c95',
  '#7773d4',
  '#e99836',
  '#487bc1',
  '#d46581',
  '#67923c',
  '#ac65b0',
  '#458a68',
  '#bb794e',
  '#71859c'
]

export function RankedAccounts({ title, period, icon, rows, loading }: Props) {
  const [expanded, setExpanded] = useState(false)
  const accounts = rows ?? []
  const total = sum(accounts)
  const visible = accounts.slice(0, expanded ? accounts.length : 3)

  const slices = visible.map((row, index) => ({
    id: row.id,
    name: row.name,
    value: new ReportDecimal(row.amount),
    color: sliceColors[index]
  }))

  if (visible.length < accounts.length) {
    const remaining = accounts.slice(visible.length)

    slices.push({
      id: 'other',
      name: `Other ranked accounts (${remaining.length})`,
      value: sum(remaining),
      color: '#8693a5'
    })
  }

  let stop = 0

  const gradient = slices
    .map(({ value, color }) => {
      const start = stop

      stop += value.div(total).times(100).toNumber()

      return `${color} ${start}% ${stop}%`
    })
    .join(', ')

  return (
    <Card variant='outlined' component='section' aria-label={title} sx={{ height: '100%' }}>
      <CardContent>
        <Stack direction='row' gap={2.5} alignItems='center'>
          <Box component='i' aria-hidden='true' className={icon} sx={{ color: 'text.secondary', fontSize: 22 }} />
          <div>
            <Typography component='h2' variant='h6'>
              {title}
            </Typography>
            <Typography variant='caption' color='text.secondary'>
              Share of ranked amount · {period} to date
            </Typography>
          </div>
        </Stack>
        {loading ? (
          <Skeleton sx={{ mt: 2 }} />
        ) : slices.length ? (
          <Stack direction={{ xs: 'column', sm: 'row' }} gap={4} alignItems='center' sx={{ mt: 4 }}>
            <Box
              aria-hidden
              sx={{
                width: 112,
                height: 112,
                flexShrink: 0,
                borderRadius: '50%',
                display: 'grid',
                placeItems: 'center',
                background: slices.length === 1 ? slices[0].color : `conic-gradient(${gradient})`
              }}
            >
              <Stack
                alignItems='center'
                justifyContent='center'
                sx={{ width: 80, height: 80, borderRadius: '50%', bgcolor: 'background.paper' }}
              >
                <Typography variant='h4'>{accounts.length}</Typography>
                <Typography variant='caption' color='text.secondary'>
                  {accounts.length === 1 ? 'account' : 'accounts'}
                </Typography>
              </Stack>
            </Box>
            <Box component='ul' sx={{ m: 0, p: 0, listStyle: 'none', flex: 1, minWidth: 0, alignSelf: 'stretch' }}>
              {slices.map(row => (
                <Stack
                  component='li'
                  key={row.id}
                  direction='row'
                  alignItems='baseline'
                  gap={2}
                  sx={{ py: 1.5, borderBottom: 1, borderColor: 'divider' }}
                >
                  <Box
                    aria-hidden
                    sx={{ width: 9, height: 9, borderRadius: '50%', flexShrink: 0, bgcolor: row.color }}
                  />
                  <Typography variant='body2' sx={{ flex: 1, overflowWrap: 'anywhere' }}>
                    {row.name}
                  </Typography>
                  <Stack alignItems='flex-end' sx={{ fontVariantNumeric: 'tabular-nums' }}>
                    <Typography variant='body2'>{formatReportMoney(row.value)}</Typography>
                    <Typography variant='caption' color='text.secondary'>
                      {percent.format(row.value.div(total).toNumber())}
                    </Typography>
                  </Stack>
                </Stack>
              ))}
            </Box>
          </Stack>
        ) : (
          <Typography variant='body2' color='text.secondary' sx={{ mt: 2 }}>
            {rows ? 'No positive balances this month.' : 'Ranking unavailable.'}
          </Typography>
        )}
        {accounts.length > 3 && (
          <Button size='small' color='secondary' aria-expanded={expanded} onClick={() => setExpanded(!expanded)}>
            {expanded ? 'Show fewer' : `Show all ${accounts.length}`}
          </Button>
        )}
      </CardContent>
    </Card>
  )
}
