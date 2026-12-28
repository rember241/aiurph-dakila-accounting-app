'use client'

import { useMemo, useState } from 'react'

import {
  Button,
  Divider,
  IconButton,
  MenuItem,
  Select,
  Stack,
  TextField,
  Tooltip,
  Typography
} from '@mui/material'

import type { Dayjs } from 'dayjs'
import dayjs from 'dayjs'

import CustomPageHeader from '@components/app/CustomPageHeader'
import PeriodRangePicker from '@components/app/Accounting/PeriodRangePicker'
import MultipleAccountSelect from '@components/app/Accounting/MultipleAccountSelect'
import { reportAccounts } from '@/features/(protected)/accounting/reports/report-accounts'
import { formatReportMoney, ReportDecimal } from '@/features/(protected)/accounting/reports/report-money'
import IncomeStatementReportBody from '@views/(protected)/accounting/reports/income-statement/components/IncomeStatementReportBody'
import { useGenerateIncomeStatementQuery } from '@/features/(protected)/accounting/reports/income-statement/api/income-statement.queries'
import CustomDrawer from '@components/app/Accounting/CustomDrawer'
import DrawerActions from '@components/app/DrawerActions'
import { validPriorPeriod, validRange } from '@components/app/Accounting/reportDates'
import AccountTransactionsModal from '@components/app/Accounting/AccountTransactionsModal'
import type { IncomeStatementAccount } from '@/features/(protected)/accounting/reports/income-statement/model/income-statement.types'
import { AppliedHeader, CurrencyReview, NoReportAccounts, ReportNotice, ReportScope, type ReportProps } from '../ReportScope'
import PrintableReportFrame from '@components/app/Accounting/PrintableReportFrame'
import ReportSummaryCards from '@components/app/Accounting/ReportSummaryCards'

function IncomeStatement({ companyId, companyName, companySettings, accountsData }: ReportProps) {
  // Filter drawer states
  const [isDrawerOpen, setIsDrawerOpen] = useState(false)
  const [startDate, setStartDate] = useState<Dayjs>(dayjs().startOf('month'))
  const [endDate, setEndDate] = useState<Dayjs>(dayjs().endOf('month'))
  const [accountSelection, setSelectedAccounts] = useState<string[] | null>(null)
  const [compareWithOption, setCompareWithOption] = useState<'period' | 'fiscalYear' | 'specific' | ''>('')
  const [numberOfPeriods, setNumberOfPeriods] = useState<number>(1)
  const [compareStartDate, setCompareStartDate] = useState<Dayjs>(dayjs().subtract(1, 'month').startOf('month'))
  const [compareEndDate, setCompareEndDate] = useState<Dayjs>(dayjs().subtract(1, 'month').endOf('month'))

  // Account transaction modal state and content
  const [accountToView, setAccountToView] = useState<IncomeStatementAccount | null>(null)

  const datesValid =
    validRange(startDate, endDate) &&
    (compareWithOption !== 'specific' || validPriorPeriod(startDate, compareStartDate, compareEndDate))

  // Group posting accounts by their core types and extract only revenue and expense accounts for the dropdown component
  const accountOptions = useMemo(() => {
    const groupedAccounts = reportAccounts(accountsData.data)

    return groupedAccounts.filter(account => account.type === 'revenue' || account.type === 'expense')
  }, [accountsData])

  const selectedAccounts = accountSelection ?? accountOptions.map(account => account.id)

  const report = useGenerateIncomeStatementQuery(
    companyId,
    {
      startDate: startDate.format('YYYY-MM-DD'),
      endDate: endDate.format('YYYY-MM-DD'),
      accountIds: selectedAccounts,
      compareWith: compareWithOption,
      numberOfPeriods,
      compareStartDate: compareStartDate.format('YYYY-MM-DD'),
      compareEndDate: compareEndDate.format('YYYY-MM-DD')
    },
    accountOptions.length > 0
  )

  const { data: reportData, busy: isReportFetching } = report
  const hasProfit = new ReportDecimal(reportData?.netTotal[0] ?? 0).gte(0)
  const partial = reportData?.isPartial ?? false
  const title = partial ? 'Income Statement — Partial statement' : 'Income Statement'
  const headerStartDate = dayjs(report.applied?.startDate)
  const headerEndDate = dayjs(report.applied?.endDate)

  const dateText = headerStartDate.isSame(headerEndDate, 'day')
    ? `For ${headerStartDate.format('MMMM DD, YYYY')}`
    : `${headerStartDate.format('MMMM DD, YYYY')} to ${headerEndDate.format('MMMM DD, YYYY')}`

  return (
    <>
      {/* Income Statement Header */}
      <CustomPageHeader
        title='Income Statement'
        description='Revenue, gains, expenses and net profit or loss for the selected period'
      >
        {/* Hide buttons if no accounts have been made */}
        {accountOptions.length !== 0 && (
          <Stack gap={2} direction='row' alignItems='center' justifyContent='flex-end'>
            {/* Filter Button */}
            <Button
              color='secondary'
              startIcon={<i className='bx-slider' />}
              onClick={() => setIsDrawerOpen(true)}
              disabled={!accountOptions.length || isReportFetching || report.exporting}
            >
              Filters
            </Button>

            {/* Generate Report Button */}
            <Tooltip
              placement='bottom-end'
              title='No accounts have been selected'
              disableFocusListener={selectedAccounts.length > 0}
              disableHoverListener={selectedAccounts.length > 0}
            >
              <span>
                <Button
                  color='primary'
                  variant='contained'
                  onClick={report.generate}
                  disabled={
                    !datesValid ||
                    !selectedAccounts.length ||
                    !accountOptions.length ||
                    isReportFetching ||
                    report.exporting
                  }
                >
                  Generate
                </Button>
              </span>
            </Tooltip>
          </Stack>
        )}
      </CustomPageHeader>

      {/* Filter Drawer */}
      <CustomDrawer
        allowDismiss
        width={560}
        title='Filter Options'
        subtitle='Configure date ranges and select accounts'
        open={isDrawerOpen}
        onClose={() => setIsDrawerOpen(false)}
      >
        <Stack gap={4} sx={{ p: 5, minHeight: '100%' }} justifyContent='space-between'>
          <Stack gap={5} alignItems='flex-start'>
            {/* Date Range Picker */}
            <Stack gap={1} width='100%' alignItems='flex-start'>
              <Typography variant='h6'>Date Range</Typography>
              <PeriodRangePicker
                disabled={!accountOptions.length || isReportFetching}
                startDate={startDate}
                endDate={endDate}
                setStartDate={setStartDate}
                setEndDate={setEndDate}
              />
            </Stack>

            {/* Account Selection */}
            <MultipleAccountSelect
              disabled={!accountOptions.length || isReportFetching}
              accounts={accountOptions}
              selectedAccounts={selectedAccounts}
              setSelectedAccounts={setSelectedAccounts}
            />

            <Divider flexItem sx={{ width: '98%' }} />

            {/* "Compare With" Selection */}
            <Stack width='98%' gap={1}>
              <Typography variant='h6'>Compare With</Typography>
              <Select
                inputProps={{ 'aria-label': 'Compare with' }}
                fullWidth
                displayEmpty
                value={compareWithOption}
                onChange={event => setCompareWithOption(event.target.value)}
              >
                <MenuItem value=''>None</MenuItem>
                <MenuItem value='specific'>Specific Period</MenuItem>
                <MenuItem value='period'>Previous Period(s)</MenuItem>
                <MenuItem value='fiscalYear'>Previous Fiscal Year(s)</MenuItem>
              </Select>
            </Stack>

            {/* Number of Periods */}
            {compareWithOption.length > 0 && compareWithOption !== 'specific' && (
              <Stack width='98%' gap={1}>
                <Typography variant='h6'>
                  {compareWithOption === 'period' ? 'Number of Period(s)' : 'Number of Year(s)'}
                </Typography>
                <TextField
                  fullWidth
                  value={numberOfPeriods}
                  onFocus={e => e.target.select()}
                  onChange={e => {
                    // Only allow numbers
                    const sanitizedValue = e.target.value.replace(/\D/g, '')

                    if (sanitizedValue === '') return

                    // Limit period/fiscal year range from 1-36
                    const num = Math.min(Math.max(Number(sanitizedValue), 1), 36)

                    setNumberOfPeriods(num)
                  }}
                  slotProps={{
                    htmlInput: {
                      'aria-label': compareWithOption === 'period' ? 'Number of periods' : 'Number of years',
                      style: { textAlign: 'center' }
                    },
                    input: {
                      startAdornment: (
                        <IconButton
                          aria-label='Decrease comparison count'
                          onClick={() => {
                            if (numberOfPeriods != 1) setNumberOfPeriods(numberOfPeriods - 1)
                          }}
                        >
                          <i className='bx-minus' />
                        </IconButton>
                      ),
                      endAdornment: (
                        <IconButton
                          aria-label='Increase comparison count'
                          onClick={() => {
                            if (numberOfPeriods != 36) setNumberOfPeriods(numberOfPeriods + 1)
                          }}
                        >
                          <i className='bx-plus' />
                        </IconButton>
                      )
                    }
                  }}
                />
                <Typography variant='caption'>
                  {`Max ${compareWithOption === 'period' ? 'periods' : 'years'}: 36 (Larger comparisons may break print/PDF layouts)`}
                </Typography>
              </Stack>
            )}

            {/* Specific Period Picker */}
            {compareWithOption.length > 0 && compareWithOption === 'specific' && (
              <Stack gap={1} width='100%' alignItems='flex-start'>
                <Typography variant='h6'>Period to Compare With</Typography>
                <PeriodRangePicker
                  disabled={!accountOptions.length || isReportFetching}
                  startDate={compareStartDate}
                  endDate={compareEndDate}
                  setStartDate={setCompareStartDate}
                  setEndDate={setCompareEndDate}
                />
              </Stack>
            )}
          </Stack>

          {/* Filter Buttons */}
          {!datesValid && (
            <Typography role='alert' color='error'>
              {validRange(startDate, endDate)
                ? 'Choose a valid comparison period ending before the report starts.'
                : 'Check the start and end dates.'}
            </Typography>
          )}
          <DrawerActions>
            <Button color='secondary' onClick={() => setIsDrawerOpen(false)}>
              Close
            </Button>
            <Button
              color='primary'
              variant='contained'
              disabled={!datesValid || !selectedAccounts.length || !accountOptions.length || isReportFetching}
              onClick={() => {
                setIsDrawerOpen(false)
                report.generate()
              }}
            >
              Generate
            </Button>
          </DrawerActions>
        </Stack>
      </CustomDrawer>

      {accountOptions.length === 0 ? (
        <NoReportAccounts description='Set up revenue and expense accounts to generate an income statement.' />
      ) : !reportData ? (
        <ReportNotice report={report} />
      ) : (
        <Stack gap={5} direction='column' alignItems='stretch' justifyContent='flex-start'>
          <ReportNotice report={report} />
          <AppliedHeader
            ready={report.ready}
            companyName={companyName}
            reportType={title}
            dateText={dateText}
            isLoading={false}
            handleDownload={format => report.download?.(format, partial)}
            exporting={report.exporting}
            handlePrint={report.print}
            status={
              partial
                ? { label: `${report.applied?.accountIds.length} accounts selected`, color: 'warning' }
                : { label: hasProfit ? 'Net profit' : 'Net loss', color: hasProfit ? 'success' : 'error' }
            }
          />

          <ReportSummaryCards
            loading={false}
            items={[
              {
                label: 'Total Revenue',
                value: formatReportMoney(reportData.totalRevenue[0]),
                icon: 'bx-trending-up',
                tone: 'success'
              },
              {
                label: 'Total Expenses',
                value: formatReportMoney(reportData.totalExpense[0]),
                icon: 'bx-trending-down',
                tone: 'error'
              },
              {
                label: 'Net Profit / Loss',
                value: formatReportMoney(reportData.netTotal[0]),
                icon: 'bx-line-chart',
                tone: hasProfit ? 'info' : 'warning',
                caption: `${new Set(reportData.accounts.map(account => account.id)).size} accounts shown`
              }
            ]}
          />

          <PrintableReportFrame
            company={companySettings}
            fallbackCompanyName={companyName}
            documentTitle={title}
            subtitle={dateText}
          >
            <CurrencyReview message={report.currencyReview} />
            <IncomeStatementReportBody
              data={reportData}
              isLoading={false}
              handleViewingTransaction={setAccountToView}
            />
          </PrintableReportFrame>
        </Stack>
      )}

      {/* Account Transaction Modal */}
      <AccountTransactionsModal
        open={report.ready && !!accountToView && !!reportData?.accounts.includes(accountToView)}
        onClose={() => setAccountToView(null)}
        account={accountToView}
        startDate={headerStartDate}
        endDate={headerEndDate.endOf('day')}
      />
    </>
  )
}

export default function IncomeStatementPage() {
  return <ReportScope page={IncomeStatement} />
}
