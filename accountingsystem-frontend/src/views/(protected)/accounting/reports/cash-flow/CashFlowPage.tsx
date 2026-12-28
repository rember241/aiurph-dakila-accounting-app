'use client'

import { useState } from 'react'

import type { Dayjs } from 'dayjs'
import dayjs from 'dayjs'

import { Button, Paper, Stack } from '@mui/material'

import { useCashFlowQuery } from '@/features/(protected)/accounting/reports/cash-flow/api/cash-flow.queries'
import { reportAccounts } from '@/features/(protected)/accounting/reports/report-accounts'
import CustomPageHeader from '@components/app/CustomPageHeader'

import CashFlowReportView, { cashFlowNeedsReview } from './components/CashFlowReportView'
import { validRange } from '@components/app/Accounting/reportDates'
import PrintableReportFrame from '@components/app/Accounting/PrintableReportFrame'
import ReportSummaryCards from '@components/app/Accounting/ReportSummaryCards'
import CashFlowFiltersDrawer from '@views/(protected)/accounting/reports/cash-flow/components/CashFlowFiltersDrawer'
import { formatReportMoney, ReportDecimal } from '@/features/(protected)/accounting/reports/report-money'

import { AppliedHeader, CurrencyReview, NoReportAccounts, ReportNotice, ReportScope, type ReportProps } from '../ReportScope'

type CashFlowComparisonMode = 'previous_period' | 'previous_year' | 'custom'

function periodLabel(start: string, end: string) {
  const from = dayjs(start).format('MMMM DD, YYYY')

  return start === end ? from : `${from} to ${dayjs(end).format('MMMM DD, YYYY')}`
}

function CashFlowPage({ companyId, companyName, companySettings, accountsData }: ReportProps) {
  // Filter drawer state
  const [isDrawerOpen, setIsDrawerOpen] = useState(false)

  // States for date ranges and selected account IDs
  const [startDate, setStartDate] = useState<Dayjs>(dayjs().startOf('month'))
  const [endDate, setEndDate] = useState<Dayjs>(dayjs().endOf('month'))

  const [compareEnabled, setCompareEnabled] = useState(false)
  const [comparisonMode, setComparisonMode] = useState<CashFlowComparisonMode>('previous_period')
  const [comparisonStartDate, setComparisonStartDate] = useState<Dayjs>(dayjs().subtract(1, 'month').startOf('month'))
  const [comparisonEndDate, setComparisonEndDate] = useState<Dayjs>(dayjs().subtract(1, 'month').endOf('month'))

  const datesValid =
    validRange(startDate, endDate) &&
    (!compareEnabled || comparisonMode !== 'custom' || validRange(comparisonStartDate, comparisonEndDate))

  // Laravel classifies cash by detail codes and ancestry, including inactive
  // historical accounts. A local name check could hide a valid statement.
  const areAccountsFound = reportAccounts(accountsData.data).some(account => account.type === 'asset')

  const report = useCashFlowQuery(
    companyId,
    {
      startDate: startDate.format('YYYY-MM-DD'),
      endDate: endDate.format('YYYY-MM-DD'),
      compareEnabled,
      comparisonMode,
      comparisonStartDate: comparisonStartDate.format('YYYY-MM-DD'),
      comparisonEndDate: comparisonEndDate.format('YYYY-MM-DD')
    },
    areAccountsFound
  )

  const { data: reportData, applied, busy: isReportFetching, generate: handleReportGeneration } = report
  const period = applied ? periodLabel(applied.startDate, applied.endDate) : ''
  const comparison = reportData?.comparisonPeriod

  const dateText = comparison
    ? `${period} · Compared with ${periodLabel(comparison.startDate, comparison.endDate)}`
    : period

  const reconciled = reportData && !reportData.currencyReview && !cashFlowNeedsReview(reportData)

  return (
    <>
      {/* Cash Flow Header */}
      <CustomPageHeader
        title='Cash Flow'
        description='Shows movement of cash across business activities over a selected period'
      >
        {/* Hide buttons if there are no cash posting accounts */}
        {areAccountsFound && (
          <Stack gap={2} direction='row' alignItems='center' justifyContent='flex-end'>
            {/* Filter Button */}
            <Button
              color='secondary'
              startIcon={<i className='bx-slider' />}
              onClick={() => setIsDrawerOpen(true)}
              disabled={isReportFetching}
            >
              Filters
            </Button>

            {/* Generate Report Button */}
            <Button
              color='primary'
              variant='contained'
              onClick={handleReportGeneration}
              disabled={isReportFetching || !datesValid}
            >
              Generate
            </Button>
          </Stack>
        )}
      </CustomPageHeader>

      {/* Filter Drawer */}
      <CashFlowFiltersDrawer
        datesValid={datesValid}
        open={isDrawerOpen}
        disabled={isReportFetching}
        startDate={startDate}
        endDate={endDate}
        compareEnabled={compareEnabled}
        comparisonMode={comparisonMode}
        comparisonStartDate={comparisonStartDate}
        comparisonEndDate={comparisonEndDate}
        onClose={() => setIsDrawerOpen(false)}
        onGenerate={handleReportGeneration}
        setStartDate={setStartDate}
        setEndDate={setEndDate}
        setCompareEnabled={setCompareEnabled}
        setComparisonMode={setComparisonMode}
        setComparisonStartDate={setComparisonStartDate}
        setComparisonEndDate={setComparisonEndDate}
      />

      {!areAccountsFound ? (
        <NoReportAccounts description='Set up a cash posting account to generate a cash flow statement.' />
      ) : (
        <>
          <ReportNotice report={report} />
          {reportData && (
            <Stack gap={5} direction='column' alignItems='stretch' justifyContent='flex-start'>
              <AppliedHeader
                ready={report.ready}
                companyName={companyName}
                reportType='Cash Flow Statement'
                dateText={dateText}
                isLoading={false}
                handlePrint={report.print}
                status={{
                  label: reconciled ? 'Reconciled' : 'Review required',
                  color: reconciled ? 'success' : 'warning'
                }}
              />

              <ReportSummaryCards
                loading={false}
                items={[
                  {
                    label: 'Opening Cash',
                    value: formatReportMoney(reportData.openingBalance),
                    icon: 'bx-wallet-alt',
                    tone: 'primary'
                  },
                  {
                    label: 'Net classified cash flow',
                    value: formatReportMoney(reportData.netChange),
                    icon: 'bx-transfer',
                    tone: reconciled && new ReportDecimal(reportData.netChange).gte(0) ? 'success' : 'warning',
                    caption: cashFlowNeedsReview(reportData) ? 'Excludes unclassified movements' : undefined
                  },
                  {
                    label: 'Ending Cash',
                    value: formatReportMoney(reportData.endingBalance),
                    icon: 'bx-money',
                    tone: 'info',
                    caption: reportData.unmappedTransactions?.length
                      ? `${reportData.unmappedTransactions.length} movements need review`
                      : 'Balance in cash accounts'
                  }
                ]}
              />

              <PrintableReportFrame
                company={companySettings}
                fallbackCompanyName={companyName}
                documentTitle='Cash Flow Statement'
                subtitle={dateText}
              >
                <CurrencyReview message={reportData.currencyReview} />
                <Paper sx={{ p: { xs: 3, sm: 5 } }}>
                  <CashFlowReportView data={reportData} />
                </Paper>
              </PrintableReportFrame>
            </Stack>
          )}
        </>
      )}
    </>
  )
}

export default function CashFlowReport() {
  return <ReportScope page={CashFlowPage} />
}
