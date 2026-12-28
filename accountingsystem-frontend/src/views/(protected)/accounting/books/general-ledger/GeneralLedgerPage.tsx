'use client'

import { useMemo, useState } from 'react'

import { useSearchParams } from 'next/navigation'

import { Alert, Box, Button, Paper, Stack, Tooltip, Typography } from '@mui/material'

import type { Dayjs } from 'dayjs'
import dayjs from 'dayjs'

import CustomPageHeader from '@components/app/CustomPageHeader'
import FilterTabs from '@components/app/Accounting/FilterTabs'
import { ACCOUNT_FILTERS } from '@/features/(protected)/accounting/setup/chart-of-accounts/model/accounts.types'
import MultipleAccountSelect from '@components/app/Accounting/MultipleAccountSelect'
import PeriodRangePicker from '@components/app/Accounting/PeriodRangePicker'
import LedgerAccountsTable from './componenets/LedgerAccountsTable'
import { reportAccounts } from '@/features/(protected)/accounting/reports/report-accounts'
import { useGeneralLedgerAccountsQuery } from '@/features/(protected)/accounting/books/general-ledger/api/general-ledger.queries'
import CustomDrawer from '@components/app/Accounting/CustomDrawer'
import DrawerActions from '@components/app/DrawerActions'
import { CurrencyReview, NoReportAccounts, ReportNotice, ReportScope, type ReportProps } from '../../reports/ReportScope'
import ReportSummaryCards from '@components/app/Accounting/ReportSummaryCards'
import PrintableReportFrame from '@components/app/Accounting/PrintableReportFrame'
import { formatReportMoney, ReportDecimal } from '@/features/(protected)/accounting/reports/report-money'

function GeneralLedgerPage(props: ReportProps) {
  const account = useSearchParams().get('account')
  const all = useMemo(() => reportAccounts(props.accountsData.data), [props.accountsData])

  if (account !== null && !all.some(option => option.id === account)) {
    return <Alert severity='warning'>This posting account is unavailable. Check the current company and account.</Alert>
  }

  return <LedgerView key={account} {...props} all={all} account={account} />
}

function LedgerView({
  companyId,
  companyName,
  all,
  account
}: ReportProps & { all: ReturnType<typeof reportAccounts>; account: string | null }) {
  // Filter drawer state
  const [isDrawerOpen, setIsDrawerOpen] = useState<boolean>(false)

  // Date range and selected accounts
  const [startDate, setStartDate] = useState<Dayjs>(dayjs().startOf('month'))
  const [endDate, setEndDate] = useState<Dayjs>(dayjs().endOf('month'))
  const [selectedAccountIds, setSelectedAccounts] = useState<string[] | null>(account ? [account] : null)
  const dates = { startDate: startDate.format('YYYY-MM-DD'), endDate: endDate.format('YYYY-MM-DD') }
  const invalidDates = !startDate.isValid() || !endDate.isValid() || startDate.isAfter(endDate, 'day')
  const report = useGeneralLedgerAccountsQuery(companyId, all, { ...dates, filter: '', accountIds: selectedAccountIds })
  const { applied, busy: isLedgerDataFetching } = report
  const accountFilter = applied?.filter ?? ''
  const accountOptions = report.data?.options ?? all
  const selectedAccounts = selectedAccountIds ?? accountOptions.map(account => account.id)

  const filterError = invalidDates
    ? 'Enter valid dates with the start on or before the end.'
    : !selectedAccounts.length
      ? 'No accounts have been selected.'
      : ''

  const ledgerData = report.data?.rows
  const subHeaderStartDate = dayjs(applied?.startDate)
  const subHeaderEndDate = dayjs(applied?.endDate)

  const handleUpdateDisplay = () => {
    if (filterError || report.busy) return

    setIsDrawerOpen(false)
    report.submit({ ...dates, filter: accountFilter, accountIds: selectedAccountIds })
  }

  const periodLabel = subHeaderStartDate.isSame(subHeaderEndDate, 'day')
    ? subHeaderStartDate.format('MMM D, YYYY')
    : `${subHeaderStartDate.format('MMM D, YYYY')} – ${subHeaderEndDate.format('MMM D, YYYY')}`

  const ledgerSummary = useMemo(
    () =>
      (ledgerData ?? []).reduce(
        (summary, account) => ({
          debit: summary.debit.plus(account.debit),
          credit: summary.credit.plus(account.credit),
          transactions: summary.transactions + account.transactions.length
        }),
        { debit: new ReportDecimal(0), credit: new ReportDecimal(0), transactions: 0 }
      ),
    [ledgerData]
  )

  return (
    <>
      {/* General Ledger Header */}
      <CustomPageHeader title='General Ledger' description='View financial transactions across all accounts'>
        {/* Hide buttons if there are no accounts to choose from */}
        {accountOptions.length !== 0 && (
          <Stack gap={2} direction='row' flexWrap='wrap' sx={{ '& .MuiButton-root': { minHeight: 44 } }}>
            {/* Filter Button */}
            <Button
              disabled={isLedgerDataFetching}
              color='secondary'
              onClick={() => setIsDrawerOpen(true)}
              startIcon={<i className='bx-slider' />}
            >
              Filters
            </Button>

            {/* Update Display Button */}
            <Tooltip placement='bottom-end' title={filterError}>
              <span>
                <Button
                  disabled={!!filterError || isLedgerDataFetching}
                  variant='contained'
                  onClick={handleUpdateDisplay}
                >
                  Update
                </Button>
              </span>
            </Tooltip>
          </Stack>
        )}
      </CustomPageHeader>

      <Paper sx={{ mb: 3, pt: 2 }}>
        <FilterTabs
          label='Filter ledger accounts'
          value={accountFilter}
          options={ACCOUNT_FILTERS}
          disabled={isLedgerDataFetching || !all.length || (!applied && invalidDates)}
          onChange={value => {
            setSelectedAccounts(null)
            report.submit({
              startDate: applied?.startDate ?? dates.startDate,
              endDate: applied?.endDate ?? dates.endDate,
              filter: value,
              accountIds: null
            })
          }}
        />
      </Paper>

      {/* Filter Drawer */}
      <CustomDrawer
        allowDismiss
        width={560}
        title='Filter Options'
        subtitle='Configure date ranges and select accounts'
        open={isDrawerOpen}
        onClose={() => setIsDrawerOpen(false)}
      >
        <Stack gap={5} sx={{ p: 5, minHeight: '100%' }} justifyContent='space-between'>
          <Stack gap={5} alignItems='flex-start' justifyContent='flex-start'>
            {/* Date Range Picker */}
            <Stack gap={1} width='100%' alignItems='flex-start'>
              <Typography variant='h6'>Date Range</Typography>
              <PeriodRangePicker
                disabled={isLedgerDataFetching}
                startDate={startDate}
                endDate={endDate}
                setStartDate={setStartDate}
                setEndDate={setEndDate}
              />
            </Stack>

            {/* Account Selection */}
            <MultipleAccountSelect
              disabled={isLedgerDataFetching}
              accounts={accountOptions}
              selectedAccounts={selectedAccounts}
              setSelectedAccounts={setSelectedAccounts}
            />
            {filterError && <Alert severity='error'>{filterError}</Alert>}
          </Stack>

          <DrawerActions>
            <Button color='secondary' onClick={() => setIsDrawerOpen(false)}>
              Close
            </Button>
            <Button
              variant='contained'
              disabled={!!filterError || isLedgerDataFetching}
              onClick={handleUpdateDisplay}
            >
              Update
            </Button>
          </DrawerActions>
        </Stack>
      </CustomDrawer>

      {!!all.length && <ReportNotice report={report} />}
      {!!all.length && report.error && (
        <Button onClick={report.retry} disabled={report.busy}>
          Retry ledger request
        </Button>
      )}
      {accountOptions.length === 0 && accountFilter ? (
        <Alert severity='info'>No posting accounts match this filter.</Alert>
      ) : accountOptions.length === 0 ? (
        <NoReportAccounts description='Set up at least one posting account to view the general ledger.' />
      ) : (
        ledgerData && (
          <Box sx={{ displayPrint: report.ready ? 'block' : 'none' }}>
            {report.ready && (
              <Box sx={{ display: 'none', displayPrint: 'block' }}>
                <PrintableReportFrame
                  companyName={companyName}
                  documentTitle='General Ledger — Account balances'
                  subtitle={`${periodLabel} · ${report.data?.partial ? 'Selected accounts (partial)' : 'All accounts'}`}
                >
                  <CurrencyReview message={report.data?.currencyReview} code={report.data?.currencyCode} />
                  <Box component='table' sx={{
                    width: '100%', fontSize: 11, fontVariantNumeric: 'tabular-nums', overflowWrap: 'anywhere',
                    '& th, & td': { p: 1, textAlign: 'right', verticalAlign: 'top', borderBottom: '1px solid #cbd5e1' },
                    '& th:first-child': { textAlign: 'left', width: '30%' },
                    '& tr': { breakInside: 'avoid' }
                  }}>
                    <thead><tr><th>Account</th><th>Opening</th><th>Debit</th><th>Credit</th><th>Ending</th></tr></thead>
                    <tbody>
                      {ledgerData.map(row => (
                        <tr key={row.id}>
                          <th scope='row'>{row.code} · {row.name}</th>
                          <td>{formatReportMoney(row.openingBalance)}</td>
                          <td>{formatReportMoney(row.debit)}</td>
                          <td>{formatReportMoney(row.credit)}</td>
                          <td>{formatReportMoney(row.balance)}</td>
                        </tr>
                      ))}
                      <tr>
                        <th scope='row' colSpan={2}>Period totals</th>
                        <td>{formatReportMoney(ledgerSummary.debit)}</td>
                        <td>{formatReportMoney(ledgerSummary.credit)}</td>
                        <td />
                      </tr>
                    </tbody>
                  </Box>
                </PrintableReportFrame>
              </Box>
            )}
            <CurrencyReview message={report.data?.currencyReview} code={report.data?.currencyCode} />
            <ReportSummaryCards
              loading={false}
              items={[
                {
                  label: 'Posting Accounts',
                  value: ledgerData.length,
                  icon: 'bx-list-ul',
                  tone: 'primary',
                  caption: 'Accounts included in this ledger'
                },
                {
                  label: 'Total Debit',
                  value: formatReportMoney(ledgerSummary.debit),
                  icon: 'bx-down-arrow-circle',
                  tone: 'info'
                },
                {
                  label: 'Total Credit',
                  value: formatReportMoney(ledgerSummary.credit),
                  icon: 'bx-up-arrow-circle',
                  tone: 'success'
                },
                {
                  label: 'Transactions',
                  value: ledgerSummary.transactions,
                  icon: 'bx-transfer',
                  tone: 'warning'
                }
              ]}
            />

            {/* Sub-header */}
            <Paper variant='outlined' sx={{ mt: 5, mb: 5, p: 5, borderRadius: 3 }}>
              <Stack
                direction={{ xs: 'column', sm: 'row' }}
                gap={2}
                alignItems={{ sm: 'center' }}
                justifyContent='space-between'
              >
                <Stack alignItems='flex-start' justifyContent='center'>
                  <Typography variant='h6'>
                    Account Transactions{report.data?.partial ? ' — Partial ledger' : ''}
                  </Typography>
                  <Typography variant='subtitle2' color='text.secondary'>
                    {companyName} ·{' '}
                    {accountFilter
                      ? ACCOUNT_FILTERS.find(option => option.value === accountFilter)?.label
                      : report.data?.partial
                        ? 'Selected accounts'
                        : 'All Accounts'}
                  </Typography>
                </Stack>
                <Typography variant='subtitle2' color='text.secondary'>
                  {periodLabel}
                </Typography>
              </Stack>
            </Paper>

            <LedgerAccountsTable
              key={JSON.stringify(applied)}
              accounts={ledgerData}
              loading={isLedgerDataFetching}
              stale={!report.ready}
              periodLabel={periodLabel}
            />
          </Box>
        )
      )}
    </>
  )
}

export default function GeneralLedgerReport() {
  return <ReportScope page={GeneralLedgerPage} />
}
