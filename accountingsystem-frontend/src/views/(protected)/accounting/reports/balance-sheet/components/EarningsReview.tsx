import {
  Alert,
  Paper,
  Table,
  TableBody,
  TableCell,
  TableContainer,
  TableHead,
  TableRow,
  Typography
} from '@mui/material'

import type { EarningsComparison } from '@/features/(protected)/accounting/reports/balance-sheet/model/balance-sheet.types'
import { formatReportMoney, ReportDecimal } from '@/features/(protected)/accounting/reports/report-money'

function money(value: string | null) {
  return value === null ? 'Unavailable' : formatReportMoney(value)
}

export default function EarningsReview({ periods, partial }: { periods: EarningsComparison; partial: boolean }) {
  const missing = periods.some(
    row => !row.fiscalYearStart || row.unclosedPriorEarnings === null || row.equityIncludingUnclosedPrior === null
  )

  const unclosed = periods.some(
    row => row.unclosedPriorEarnings !== null && !new ReportDecimal(row.unclosedPriorEarnings).isZero()
  )

  return (
    <Paper variant='outlined' sx={{ p: 4, mb: 4 }}>
      <Typography variant='h6'>Earnings and reported equity</Typography>
      <Typography variant='body2' sx={{ mb: 2 }}>
        Read-only comparison. Unclosed prior earnings are not added to reported equity.
        {partial && ' Equity reflects selected accounts; earnings cover the whole company.'}
      </Typography>
      {(missing || unclosed) && (
        <Alert severity='warning' sx={{ mb: 2 }}>
          <strong>Finance review required.</strong>
          {unclosed && ' Check prior-year closing entries for the nonzero differences below.'}
          {missing &&
            ' Where a date has no unique fiscal year, current earnings cover all posted history through that date. Prior earnings are unknown.'}
        </Alert>
      )}
      <TableContainer
        role='region'
        aria-label='Equity comparison by date'
        tabIndex={0}
        sx={{ '@media print': { overflow: 'visible' } }}
      >
        <Table size='small' aria-label='Read-only earnings comparison'>
          <TableHead>
            <TableRow>
              <TableCell>As of</TableCell>
              <TableCell>Fiscal year start</TableCell>
              <TableCell align='right'>Current earnings</TableCell>
              <TableCell align='right'>Reported equity</TableCell>
              <TableCell align='right'>Difference: unclosed prior earnings</TableCell>
              <TableCell align='right'>Equity including prior earnings (comparison only)</TableCell>
            </TableRow>
          </TableHead>
          <TableBody>
            {periods.map((row, index) => (
              <TableRow key={`${row.date}-${index}`}>
                <TableCell component='th' scope='row'>
                  {row.date}
                </TableCell>
                <TableCell>{row.fiscalYearStart ?? 'Unavailable'}</TableCell>
                <TableCell align='right'>{money(row.currentEarnings)}</TableCell>
                <TableCell align='right'>{money(row.reportedEquity)}</TableCell>
                <TableCell align='right' sx={{ fontWeight: 700 }}>
                  {money(row.unclosedPriorEarnings)}
                </TableCell>
                <TableCell align='right'>{money(row.equityIncludingUnclosedPrior)}</TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </TableContainer>
    </Paper>
  )
}
