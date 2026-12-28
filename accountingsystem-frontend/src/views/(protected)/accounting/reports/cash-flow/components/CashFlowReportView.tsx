import { Fragment, useState } from 'react'

import dayjs from 'dayjs'

import {
  Alert,
  IconButton,
  Stack,
  Table,
  TableBody,
  TableCell,
  TableContainer,
  TableHead,
  TableRow,
  Typography
} from '@mui/material'

import type {
  CashFlowData,
  CashFlowSection
} from '@/features/(protected)/accounting/reports/cash-flow/model/cash-flow.types'
import {
  formatReportMoney,
  formatVariancePercent,
  ReportDecimal,
  type ReportAmount
} from '@/features/(protected)/accounting/reports/report-money'
import { CashFlowJournalEntriesCollapse } from '@components/app/Accounting/AccountJournalEntriesCollapse'

export function cashFlowNeedsReview(data: CashFlowData) {
  return [data, data.comparison].some(
    period =>
      period &&
      (period.reconciliationDifference == null ||
        new ReportDecimal(period.reconciliationDifference).abs().gte('0.01') ||
        !!period.warnings?.length ||
        !!period.unmappedTransactions?.length ||
        !!period.unmappedAccounts?.length)
  )
}

export function cashFlowStatus(data: CashFlowData & { currencyCode?: 'PHP' | null; currencyReview?: string }) {
  return data.currencyCode === 'PHP' && !data.currencyReview && !cashFlowNeedsReview(data)
    ? { label: 'Reconciled', color: 'success' } as const
    : { label: 'Review required', color: 'warning' } as const
}

function CashFlowReportView({ data }: { data: CashFlowData }) {
  // Keys of the cash flow lines whose journal entries are currently expanded
  const [expandedLineKeys, setExpandedLineKeys] = useState<Set<string>>(new Set())

  const toggleLine = (key: string) => {
    setExpandedLineKeys(prev => {
      const next = new Set(prev)

      next.has(key) ? next.delete(key) : next.add(key)

      return next
    })
  }

  const comparison = data.comparison
  const hasComparison = !!comparison
  const sections = data.sections ?? buildLegacySections(data)
  const periods = [{ label: 'Current period', report: data }]

  if (comparison) periods.push({ label: 'Comparison period', report: comparison })

  return (
    <Stack gap={3} sx={{ '& .MuiTableContainer-root': { '@media print': { overflow: 'visible' } } }}>
      {periods.map(({ label, report }) =>
        report.warnings?.length ? (
          <Alert key={label} severity='warning'>
            {hasComparison && <strong>{label}: </strong>}
            {report.warnings.join(' ')}
          </Alert>
        ) : null
      )}
      <TableContainer role='region' aria-label='Cash flow by activity' tabIndex={0}>
        <Table>
          {/* Table Header */}
          <TableHead sx={{ backgroundColor: 'primary.main' }}>
            <TableRow>
              <TableCell>ACCOUNT</TableCell>
              {hasComparison ? (
                <>
                  <TableCell align='right'>CURRENT PERIOD</TableCell>
                  <TableCell align='right'>COMPARISON PERIOD</TableCell>
                  <TableCell align='right'>VARIANCE</TableCell>
                  <TableCell align='right'>VARIANCE %</TableCell>
                </>
              ) : (
                <TableCell align='right'>TOTAL</TableCell>
              )}
            </TableRow>
          </TableHead>

          {/* Table Body */}
          <TableBody>
            {/* Opening Balance */}
            <TableRow>
              <TableCell>Beginning Cash Balance</TableCell>
              {hasComparison ? (
                <>
                  <TableCell align='right'>{formatReportMoney(data.openingBalance)}</TableCell>
                  <TableCell align='right'>{formatReportMoney(comparison.openingBalance)}</TableCell>
                  <TableCell align='right'>
                    {formatReportMoney(new ReportDecimal(data.openingBalance).minus(comparison.openingBalance))}
                  </TableCell>
                  <TableCell align='right'>
                    {formatVariancePercent(data.openingBalance, comparison.openingBalance)}
                  </TableCell>
                </>
              ) : (
                <TableCell align='right'>{formatReportMoney(data.openingBalance)}</TableCell>
              )}
            </TableRow>

            {sections.map(section => (
              <Fragment key={section.key}>
                <TableRow key={`${section.key}-heading`}>
                  <TableCell colSpan={hasComparison ? 5 : 2} sx={{ borderBottom: 'none' }}>
                    Cash Flow from {section.label}
                  </TableCell>
                </TableRow>
                {section.lines.map(item => {
                  const lineKey = `${section.key}-${item.accountId ?? item.accountName}`
                  const isExpanded = expandedLineKeys.has(lineKey)
                  const transactions = item.transactions ?? []

                  return (
                    <Fragment key={lineKey}>
                      <TableRow hover>
                        <TableCell sx={{ pl: 6, borderBottom: 'none' }}>
                          <Stack direction='row' alignItems='center' gap={1}>
                            <IconButton
                              size='small'
                              onClick={() => toggleLine(lineKey)}
                              aria-expanded={isExpanded}
                              aria-label={`${isExpanded ? 'Collapse' : 'Expand'} journal entries for ${item.accountName}`}
                            >
                              <i
                                className='bx-chevron-right'
                                style={{
                                  display: 'inline-block',
                                  transition: 'transform 0.15s ease',
                                  transform: isExpanded ? 'rotate(90deg)' : 'rotate(0deg)'
                                }}
                              />
                            </IconButton>
                            {item.accountName}
                          </Stack>
                        </TableCell>
                        {hasComparison ? (
                          <>
                            <TableCell align='right' sx={{ borderBottom: 'none' }}>
                              {formatReportMoney(item.currentAmount)}
                            </TableCell>
                            <TableCell align='right' sx={{ borderBottom: 'none' }}>
                              {formatReportMoney(item.previousAmount)}
                            </TableCell>
                            <TableCell align='right' sx={{ borderBottom: 'none' }}>
                              {formatReportMoney(item.varianceAmount)}
                            </TableCell>
                            <TableCell align='right' sx={{ borderBottom: 'none' }}>
                              {formatPercent(item.variancePercent)}
                            </TableCell>
                          </>
                        ) : (
                          <TableCell align='right' sx={{ borderBottom: 'none' }}>
                            {formatReportMoney(item.currentAmount)}
                          </TableCell>
                        )}
                      </TableRow>

                      <CashFlowJournalEntriesCollapse
                        open={isExpanded}
                        colSpan={hasComparison ? 5 : 2}
                        transactions={transactions}
                      />
                    </Fragment>
                  )
                })}
                <TableRow key={`${section.key}-total`}>
                  <TableCell>Net Cash from {section.label}</TableCell>
                  {hasComparison ? (
                    <>
                      <TableCell align='right'>{formatReportMoney(section.currentTotal)}</TableCell>
                      <TableCell align='right'>{formatReportMoney(section.previousTotal)}</TableCell>
                      <TableCell align='right'>{formatReportMoney(section.varianceAmount)}</TableCell>
                      <TableCell align='right'>{formatPercent(section.variancePercent)}</TableCell>
                    </>
                  ) : (
                    <TableCell align='right'>{formatReportMoney(section.currentTotal)}</TableCell>
                  )}
                </TableRow>
              </Fragment>
            ))}

            {/* Net Change and Ending Balance */}
            <TableRow>
              <TableCell>Net classified cash flow</TableCell>
              {hasComparison ? (
                <>
                  <TableCell align='right'>{formatReportMoney(data.netChange)}</TableCell>
                  <TableCell align='right'>{formatReportMoney(comparison.netChange)}</TableCell>
                  <TableCell align='right'>
                    {formatReportMoney(data.summary?.netCashFlowVariance)}
                  </TableCell>
                  <TableCell align='right'>
                    {formatVariancePercent(data.netChange, comparison.netChange)}
                  </TableCell>
                </>
              ) : (
                <TableCell align='right'>{formatReportMoney(data.netChange)}</TableCell>
              )}
            </TableRow>
            {cashFlowNeedsReview(data) && (
              <TableRow>
                <TableCell>Reconciliation difference</TableCell>
                {periods.map(({ label, report }) => (
                  <TableCell key={label} align='right'>
                    {formatReportMoney(report.reconciliationDifference)}
                  </TableCell>
                ))}
                {hasComparison && <TableCell colSpan={2} />}
              </TableRow>
            )}
            <TableRow>
              <TableCell>Actual change in cash</TableCell>
              {periods.map(({ label, report }) => (
                <TableCell key={label} align='right'>
                  {formatReportMoney(new ReportDecimal(report.endingBalance).minus(report.openingBalance))}
                </TableCell>
              ))}
              {hasComparison && <TableCell colSpan={2} />}
            </TableRow>
            <TableRow>
              <TableCell>Ending Cash Balance</TableCell>
              {hasComparison ? (
                <>
                  <TableCell align='right'>{formatReportMoney(data.endingBalance)}</TableCell>
                  <TableCell align='right'>{formatReportMoney(comparison.endingBalance)}</TableCell>
                  <TableCell align='right'>
                    {formatReportMoney(data.summary?.endingCashVariance)}
                  </TableCell>
                  <TableCell align='right'>
                    {formatVariancePercent(data.endingBalance, comparison.endingBalance)}
                  </TableCell>
                </>
              ) : (
                <TableCell align='right'>{formatReportMoney(data.endingBalance)}</TableCell>
              )}
            </TableRow>
          </TableBody>
        </Table>
      </TableContainer>

      {periods.map(({ label, report }) =>
        report.unmappedTransactions?.length ? (
          <Stack key={label}>
            <Typography variant='subtitle2' sx={{ mb: 2 }}>
              Unmapped Cash Movements{hasComparison ? ` · ${label}` : ''}
            </Typography>
            <TableContainer role='region' aria-label={`Unmapped cash movements: ${label}`} tabIndex={0}>
              <Table size='small'>
                <TableHead>
                  <TableRow>
                    <TableCell>Date</TableCell>
                    <TableCell>Journal Entry</TableCell>
                    <TableCell>Reason</TableCell>
                    <TableCell align='right'>Amount</TableCell>
                  </TableRow>
                </TableHead>
                <TableBody>
                  {report.unmappedTransactions.map(transaction => (
                    <TableRow key={`${transaction.journalEntryId}-${transaction.amount}`}>
                      <TableCell>{dayjs(transaction.entryDate).format('MMM DD, YYYY')}</TableCell>
                      <TableCell>{transaction.journalNumber}</TableCell>
                      <TableCell>{transaction.reason}</TableCell>
                      <TableCell align='right'>{formatReportMoney(transaction.amount)}</TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </TableContainer>
          </Stack>
        ) : null
      )}
    </Stack>
  )
}

function buildLegacySections(data: CashFlowData): CashFlowSection[] {
  const sectionDefinitions: Array<{ key: CashFlowSection['key']; label: string; total: ReportAmount }> = [
    { key: 'operating', label: 'Operating Activities', total: data.operatingTotal },
    { key: 'investing', label: 'Investing Activities', total: data.investingTotal },
    { key: 'financing', label: 'Financing Activities', total: data.financingTotal }
  ]

  return sectionDefinitions.map(section => ({
    key: section.key,
    label: section.label,
    lines:
      data?.items
        ?.filter(item => item.type === section.key)
        .map(item => ({
          accountId: item.accountId,
          accountName: item.accountName,
          currentAmount: item.total,
          previousAmount: null,
          varianceAmount: null,
          variancePercent: null,
          transactions: item.transactions ?? []
        })) ?? [],
    currentTotal: section.total,
    previousTotal: null,
    varianceAmount: null,
    variancePercent: null
  }))
}

function formatPercent(value: number | null | undefined): string {
  return typeof value === 'number' ? `${value.toFixed(2)}%` : '—'
}

export default CashFlowReportView
