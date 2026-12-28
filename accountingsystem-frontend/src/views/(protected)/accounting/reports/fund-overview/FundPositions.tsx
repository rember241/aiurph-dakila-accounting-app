import { useId, useState } from 'react'

import {
  Box,
  ButtonBase,
  Paper,
  Stack,
  Table,
  TableBody,
  TableCell,
  TableContainer,
  TableHead,
  TableRow,
  TextField,
  Typography,
  useMediaQuery
} from '@mui/material'

import { money, type Fund, type PositionField } from '@/features/(protected)/accounting/reports/fund-overview/api'

const breakdown = [
  ['opening', 'Opening'],
  ['operating', 'Operating result'],
  ['other', 'Other changes']
] as const

const balances = [
  ['change', 'Change'],
  ['closing', 'Closing']
] as const

type Actions = { ready: boolean; onOpen: (fund: Fund, field: PositionField) => void }
type Layout = { compact: boolean; phone: boolean }

function PositionRow({ fund, compact, phone, ready, onOpen }: { fund: Fund } & Layout & Actions) {
  const [expanded, setExpanded] = useState(false)
  const id = useId()
  const count = fund.issues.length
  const review = count || fund.difference !== '0.00' || fund.other !== '0.00'

  const status = count
    ? `${count} ${count === 1 ? 'issue' : 'issues'}`
    : fund.difference !== '0.00'
      ? 'Difference'
      : fund.other !== '0.00'
        ? 'Review equity'
        : 'View checks'

  const toggle = (
    <ButtonBase
      aria-label={`${fund.name} review: ${status}`}
      aria-controls={expanded ? id : undefined}
      aria-expanded={expanded}
      onClick={() => setExpanded(!expanded)}
      sx={{ textAlign: 'start', color: 'text.primary', borderRadius: 1 }}
    >
      <Box
        component='span'
        sx={{
          display: 'inline-flex',
          alignItems: 'center',
          gap: 0.5,
          py: 1,
          px: 1.5,
          borderRadius: 1,
          typography: 'body2',
          bgcolor: review ? 'warning.lightOpacity' : 'primary.lighterOpacity'
        }}
      >
        {status}
        <i className={expanded ? 'bx-chevron-up' : 'bx-chevron-down'} aria-hidden />
      </Box>
    </ButtonBase>
  )

  const amount = ([key, label]: (typeof breakdown)[number] | (typeof balances)[number]) => (
    <ButtonBase
      disabled={!ready}
      onClick={() => onOpen(fund, key)}
      aria-label={`${fund.name}, ${label}: ${money(fund[key])}`}
      sx={{
        fontWeight: key === 'closing' ? 700 : 400,
        fontVariantNumeric: 'tabular-nums',
        whiteSpace: 'nowrap',
        justifyContent: 'flex-end',
        borderRadius: 1,
        '&:hover': { textDecoration: 'underline' }
      }}
    >
      {money(fund[key])}
    </ButtonBase>
  )

  return (
    <>
      <TableRow hover>
        <TableCell component='th' scope='row' sx={{ maxWidth: phone ? '35vw' : '20vw' }}>
          <ButtonBase
            disabled={!ready}
            onClick={() => onOpen(fund, 'closing')}
            sx={{
              color: 'var(--primary-action-color)',
              textAlign: 'start',
              fontWeight: 700,
              borderRadius: 1,
              maxWidth: '100%'
            }}
          >
            {fund.name}
            <i className='bx-chevron-right' aria-hidden />
          </ButtonBase>
          {fund.status !== 'active' && (
            <Typography variant='body2' color='text.secondary' sx={{ textTransform: 'capitalize' }}>
              {fund.status}
            </Typography>
          )}
          {phone && <Box>{toggle}</Box>}
        </TableCell>
        {[...(compact ? [] : breakdown), ...balances].map(field => (
          <TableCell key={field[0]} align='right'>
            {amount(field)}
            {field[0] === 'closing' && fund.closing.startsWith('-') && <Typography variant='body2'>Deficit</Typography>}
          </TableCell>
        ))}
        {!phone && <TableCell align='right'>{toggle}</TableCell>}
      </TableRow>
      {expanded && (
        <TableRow>
          <TableCell id={id} colSpan={phone ? 3 : compact ? 4 : 7} sx={{ bgcolor: 'primary.lighterOpacity' }}>
            <Box sx={{ py: 2, px: 1 }}>
              {compact && (
                <Stack direction='row' flexWrap='wrap' gap={3}>
                  {breakdown.map(field => (
                    <Box key={field[0]}>
                      <Typography variant='body2' color='text.secondary'>
                        {field[1]}
                      </Typography>
                      {amount(field)}
                    </Box>
                  ))}
                </Stack>
              )}
              <Typography variant='subtitle2'>Closing difference: {money(fund.difference)}</Typography>
              {fund.other !== '0.00' && (
                <Typography variant='body2'>Review direct equity entries in Other changes.</Typography>
              )}
              {count > 0 && (
                <Box component='ul' sx={{ paddingInlineStart: 5, mt: 1 }}>
                  {fund.issues.map(issue => (
                    <li key={issue}>{issue}</li>
                  ))}
                </Box>
              )}
            </Box>
          </TableCell>
        </TableRow>
      )}
    </>
  )
}

export default function FundPositions({ funds, ...actions }: { funds: Fund[] } & Actions) {
  const [search, setSearch] = useState('')
  const term = search.trim().toLowerCase()
  const visible = term ? funds.filter(fund => fund.name.toLowerCase().includes(term)) : funds
  const phone = useMediaQuery('(max-width: 599px)')
  const compact = useMediaQuery('(max-width: 1023px)')

  return (
    <Paper component='section' variant='outlined' sx={{ borderRadius: 3, overflow: 'hidden' }}>
      <Stack direction='row' alignItems='center' justifyContent='space-between' flexWrap='wrap' gap={3} sx={{ p: 4 }}>
        <Typography component='h2' variant='h5' fontWeight={700}>
          Fund positions
        </Typography>
        <TextField
          size='small'
          type='search'
          label='Search funds'
          value={search}
          onChange={event => setSearch(event.target.value)}
          sx={{ width: { xs: '100%', sm: 245 } }}
        />
      </Stack>
      {term && (
        <Typography role='status' variant='body2' color='text.secondary' sx={{ px: 4, pb: 3 }}>
          Showing {visible.length} of {funds.length} funds. Company totals, print and CSV include all funds.
        </Typography>
      )}
      {visible.length ? (
        <TableContainer
          role='region'
          aria-label='Fund positions'
          tabIndex={0}
          sx={{ '&:focus-visible': { outline: '2px solid var(--primary-action-color)', outlineOffset: -2 } }}
        >
          <Table
            aria-label='Fund positions'
            size='small'
            sx={{
              '& .MuiTableCell-root': { px: { xs: 1.5, sm: 3 }, py: 1.5, color: 'text.primary' },
              '& .MuiTableCell-head': { py: 3, typography: 'subtitle2', bgcolor: 'action.hover' },
              '& tr:last-child > td, & tbody tr:last-child > th': { borderBottom: 0 }
            }}
          >
            <TableHead>
              <TableRow>
                <TableCell>Fund</TableCell>
                {[...(compact ? [] : breakdown), ...balances].map(([key, label]) => (
                  <TableCell key={key} align='right'>
                    {label}
                  </TableCell>
                ))}
                {!phone && <TableCell align='right'>Review</TableCell>}
              </TableRow>
            </TableHead>
            <TableBody>
              {visible.map(fund => (
                <PositionRow key={fund.id} fund={fund} compact={compact} phone={phone} {...actions} />
              ))}
            </TableBody>
          </Table>
        </TableContainer>
      ) : (
        <Typography role='status' sx={{ p: 4, textAlign: 'center' }}>
          {funds.length ? 'No matching funds. Try another name.' : 'No funds found for this company.'}
        </Typography>
      )}
    </Paper>
  )
}
