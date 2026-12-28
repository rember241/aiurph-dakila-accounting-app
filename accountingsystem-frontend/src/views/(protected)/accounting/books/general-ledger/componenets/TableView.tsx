import { Table, TableBody, TableCell, TableFooter, TableHead, TableRow } from '@mui/material'

import type { Decimal as DecimalType } from 'decimal.js'


import { formatReportMoney, ReportDecimal, type ReportAmount, type ReportTransaction } from '@/features/(protected)/accounting/reports/report-money'


// Props for this functional component
interface TableProps {
  totals: {
    debit: DecimalType
    credit: DecimalType
  } // An object that contains the computed debits and credits
  normalBalance: string
  openingBalance: ReportAmount
  transactionData: ReportTransaction[]
}

function TableView({ totals, normalBalance, openingBalance, transactionData }: TableProps) {
  const endingBalance =
    normalBalance === 'debit'
      ? new ReportDecimal(openingBalance).plus(totals.debit.minus(totals.credit))
      : new ReportDecimal(openingBalance).plus(totals.credit.minus(totals.debit))

  return (
    <Table>
      {/* Table Header */}
      <TableHead>
        <TableRow>
          <TableCell>
            <strong>DATE</strong>
          </TableCell>
          <TableCell>
            <strong>JOURNAL #</strong>
          </TableCell>
          <TableCell>
            <strong>DESCRIPTION</strong>
          </TableCell>
          <TableCell align='right'>
            <strong>DEBIT</strong>
          </TableCell>
          <TableCell align='right'>
            <strong>CREDIT</strong>
          </TableCell>
          <TableCell align='right'>
            <strong>BALANCE</strong>
          </TableCell>
        </TableRow>
      </TableHead>

      {/* Table Body */}
      <TableBody>
        <TableRow>
          <TableCell>-</TableCell>
          <TableCell>-</TableCell>
          <TableCell>Opening Balance</TableCell>
          <TableCell align='right'>-</TableCell>
          <TableCell align='right'>-</TableCell>
          <TableCell align='right'>{formatReportMoney(openingBalance)}</TableCell>
        </TableRow>

        {transactionData.map(transaction => (
          <TableRow key={transaction.lineId ?? transaction.id}>
            <TableCell>{transaction.date}</TableCell>
            <TableCell>{transaction.journalNumber}</TableCell>
            <TableCell>{transaction.description.length ? transaction.description : '-'}</TableCell>
            <TableCell align='right'>
              {new ReportDecimal(transaction.debit).isZero() ? '-' : formatReportMoney(transaction.debit)}
            </TableCell>
            <TableCell align='right'>
              {new ReportDecimal(transaction.credit).isZero()
                ? '-'
                : formatReportMoney(transaction.credit)}
            </TableCell>
            <TableCell align='right'>{formatReportMoney(transaction.balance)}</TableCell>
          </TableRow>
        ))}
      </TableBody>

      {/* Table Footer */}
      <TableFooter>
        <TableRow
          sx={{
            bgcolor: 'action.selected',
            '& > .MuiTableCell-root': {
              color: 'text.primary',
              typography: 'subtitle2',
              fontWeight: 700,
              fontVariantNumeric: 'tabular-nums'
            }
          }}
        >
          <TableCell component='th' scope='row' colSpan={3}>
            Ending Balance
          </TableCell>
          <TableCell align='right'>{formatReportMoney(totals.debit)}</TableCell>
          <TableCell align='right'>{formatReportMoney(totals.credit)}</TableCell>
          <TableCell align='right'>{formatReportMoney(endingBalance)}</TableCell>
        </TableRow>
      </TableFooter>
    </Table>
  )
}

export default TableView
