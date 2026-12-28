'use client'

import { useMemo, useState } from 'react'

import type { Dayjs } from 'dayjs'
import dayjs from 'dayjs'

import {
  Alert,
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

import { DatePicker, LocalizationProvider } from '@mui/x-date-pickers'

import { AdapterDayjs } from '@mui/x-date-pickers/AdapterDayjs'

import CustomPageHeader from '@components/app/CustomPageHeader'
import { balanceCheck } from '@/features/(protected)/accounting/reports/balance-sheet/model/balance-check'
import type { BalanceSheetAccount } from '@/features/(protected)/accounting/reports/balance-sheet/model/balance-sheet.types'

import { reportAccounts } from '@/features/(protected)/accounting/reports/report-accounts'
import { formatReportMoney } from '@/features/(protected)/accounting/reports/report-money'
import { useBalanceSheetQuery } from '@/features/(protected)/accounting/reports/balance-sheet/api/balance-sheet.queries'
import CustomDrawer from '@components/app/Accounting/CustomDrawer'
import DrawerActions from '@components/app/DrawerActions'
import { validPriorPeriod } from '@components/app/Accounting/reportDates'
import MultipleAccountSelect from '@components/app/Accounting/MultipleAccountSelect'
import BalanceSheetReportBody from '@views/(protected)/accounting/reports/balance-sheet/components/BalanceSheetReportBody'
import AccountTransactionsModal from '@components/app/Accounting/AccountTransactionsModal'
import { AppliedHeader, CurrencyReview, NoReportAccounts, ReportNotice, ReportScope, type ReportProps } from '../ReportScope'
import EarningsReview from './components/EarningsReview'
import PrintableReportFrame from '@components/app/Accounting/PrintableReportFrame'
import ReportSummaryCards from '@components/app/Accounting/ReportSummaryCards'

function BalanceSheet({ companyId, companyName, companySettings, accountsData }: ReportProps) {
  // Filter drawer states
  const [isDrawerOpen, setIsDrawerOpen] = useState(false)
  const [date, setDate] = useState<Dayjs>(dayjs())
  const [accountSelection, setSelectedAccounts] = useState<string[] | null>(null)
  const [compareWithOption, setCompareWithOption] = useState<'period' | 'fiscalYear' | 'specific' | ''>('')
  const [numberOfPeriods, setNumberOfPeriods] = useState<number>(1)
  const [compareDate, setCompareDate] = useState<Dayjs>(dayjs().subtract(1, 'days'))

  // Account transaction modal state and content
  const [accountToView, setAccountToView] = useState<BalanceSheetAccount | null>(null)

  const accountOptions = useMemo(() => {
    const groupedAccounts = reportAccounts(accountsData.data)

    return groupedAccounts.filter(
      account => account.type === 'asset' || account.type === 'liability' || account.type === 'equity'
    )
  }, [accountsData])

  const selectedAccounts = accountSelection ?? accountOptions.map(account => account.id)
  const datesValid = date.isValid() && (compareWithOption !== 'specific' || validPriorPeriod(date, compareDate))

  const report = useBalanceSheetQuery(
    companyId,
    {
      date: date.format('YYYY-MM-DD'),
      accountIds: selectedAccounts,
      compareWith: compareWithOption,
      numberOfPeriods,
      compareDate: compareDate.format('YYYY-MM-DD')
    },
    accountOptions.length > 0
  )

  const { data: reportData, busy: isReportFetching } = report

  const check = reportData && balanceCheck(reportData)
  const partial = reportData?.isPartial ?? false
  const title = partial ? 'Balance Sheet — Partial statement' : 'Balance Sheet'

  const headerDate = dayjs(report.applied?.date)
  const dateText = `As of ${headerDate.format('MMMM DD, YYYY')}`

  return (
    <>
      {/* Balance Sheet Header */}
      <CustomPageHeader
        title='Balance Sheet'
        description='A snapshot of assets, liabilities, and equity at a specific point in time'
      >
        {/* Hide buttons if there are no accounts made */}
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
        subtitle='Configure selected date and accounts'
        open={isDrawerOpen}
        onClose={() => setIsDrawerOpen(false)}
      >
        <Stack gap={4} sx={{ p: 5, minHeight: '100%' }} justifyContent='space-between'>
          <Stack gap={5} width='100%' alignItems='flex-start' justifyContent='flex-start'>
            {/* Date Picker */}
            <Stack gap={1} width='100%' alignItems='flex-start'>
              <Typography variant='h6'>Date</Typography>
              <LocalizationProvider dateAdapter={AdapterDayjs}>
                <DatePicker
                  label='As of date'
                  sx={{ width: '100%' }}
                  value={date}
                  onChange={(value: Dayjs | null) => setDate(value ?? dayjs(null))}
                  disabled={!accountOptions.length || isReportFetching}
                />
              </LocalizationProvider>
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
                <MenuItem value='specific'>Specific Date</MenuItem>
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

            {/* Specific Date Picker */}
            {compareWithOption.length > 0 && compareWithOption === 'specific' && (
              <Stack gap={1} width='100%' alignItems='flex-start'>
                <Typography variant='h6'>Date to Compare With</Typography>
                <LocalizationProvider dateAdapter={AdapterDayjs}>
                  <DatePicker
                    label='Comparison date'
                    maxDate={date.isValid() ? date.subtract(1, 'day') : undefined}
                    sx={{ width: '100%' }}
                    value={compareDate}
                    onChange={(value: Dayjs | null) => setCompareDate(value ?? dayjs(null))}
                    disabled={!accountOptions.length || isReportFetching}
                  />
                </LocalizationProvider>
              </Stack>
            )}
          </Stack>

          {/* Filter Buttons */}
          {!datesValid && (
            <Typography role='alert' color='error'>
              {date.isValid() ? 'Choose a comparison date before the report date.' : 'Enter a valid report date.'}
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
        <NoReportAccounts description='Set up posting accounts for assets, liabilities and equity to generate a balance sheet.' />
      ) : !reportData || !check ? (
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
                : { label: check.label, color: check.message ? 'error' : 'success' }
            }
          />

          <ReportSummaryCards
            loading={false}
            items={[
              {
                label: 'Total Assets',
                value: formatReportMoney(reportData.totalAssets[0]),
                icon: 'bx-buildings',
                tone: 'primary'
              },
              {
                label: 'Total Liabilities',
                value: formatReportMoney(reportData.totalLiabilities[0]),
                icon: 'bx-credit-card',
                tone: 'warning'
              },
              {
                label: 'Total Equity',
                value: formatReportMoney(reportData.totalEquities[0]),
                icon: 'bx-pie-chart-alt-2',
                tone: 'info'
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
            <EarningsReview periods={reportData.earningsComparison} partial={partial} />
            {check.message ? (
              <Alert severity={partial ? 'warning' : 'error'} sx={{ mb: 2, overflowWrap: 'anywhere' }}>
                {partial && 'Selected accounts only. '}
                {check.label}. {check.message}
              </Alert>
            ) : (
              <Typography sx={{ display: 'none', displayPrint: 'block' }}>
                {partial ? 'Selected account totals only' : check.label}
              </Typography>
            )}
            {reportData.accounts.some(account => account.accountType === 'nonCurrentAsset') && (
              <Alert severity='info' sx={{ mb: 2 }}>
                Review non-current assets. This group can include accounts without a recognized classification.
              </Alert>
            )}
            <BalanceSheetReportBody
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
        date={headerDate}
      />
    </>
  )
}

export default function BalanceSheetPage() {
  return <ReportScope page={BalanceSheet} />
}
