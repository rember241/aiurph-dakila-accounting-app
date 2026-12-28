'use client'

import { useMemo, useState } from 'react'

import type { Dayjs } from 'dayjs'
import dayjs from 'dayjs'

import { Alert, Button, Stack } from '@mui/material'

import { DatePicker, LocalizationProvider } from '@mui/x-date-pickers'

import { AdapterDayjs } from '@mui/x-date-pickers/AdapterDayjs'

import type { TrialBalanceAccount } from '@/features/(protected)/accounting/reports/trial-balance/model/trial-balance.types'
import { useTrialBalanceQuery } from '@/features/(protected)/accounting/reports/trial-balance/api/trial-balance.queries'
import { formatReportMoney, reportTotals } from '@/features/(protected)/accounting/reports/report-money'
import CustomPageHeader from '@components/app/CustomPageHeader'
import type { AccountTreeNode } from '@/features/(protected)/accounting/setup/chart-of-accounts/model/accounts.types'

import AccountTransactionsModal from '@components/app/Accounting/AccountTransactionsModal'
import TrialBalanceReportBody from '@views/(protected)/accounting/reports/trial-balance/components/TrialBalanceReportBody'
import { AppliedHeader, CurrencyReview, NoReportAccounts, ReportNotice, ReportScope, type ReportProps } from '../ReportScope'
import PrintableReportFrame from '@components/app/Accounting/PrintableReportFrame'
import ReportSummaryCards from '@components/app/Accounting/ReportSummaryCards'

function TrialBalance({ companyId, companyName, companySettings, accountsData }: ReportProps) {
  const [selectedDate, setSelectedDate] = useState<Dayjs | null>(dayjs())
  const [hasDateError, setHasDateError] = useState(false)
  const date = selectedDate?.isValid() && !hasDateError ? selectedDate : null

  // Account transaction modal state and content
  const [accountToView, setAccountToView] = useState<TrialBalanceAccount | null>(null)

  // Recursive utility function to check for posting accounts
  function hasPostingAccount(nodes: AccountTreeNode[]): boolean {
    for (const node of nodes) {
      if (node.is_posting) return true

      if (node.children?.length) {
        if (hasPostingAccount(node.children)) return true
      }
    }

    return false
  }

  // Flag to check if there are existing posting accounts to perform the trial balance
  const areAccountsFound = hasPostingAccount(accountsData?.data ?? [])

  const report = useTrialBalanceQuery(companyId, { date: date?.format('YYYY-MM-DD') ?? '' }, areAccountsFound)

  const { data: reportData, busy: isReportFetching } = report
  const headerDate = dayjs(report.applied?.date)
  const dateText = `As of ${headerDate.format('MMMM DD, YYYY')}`

  const totals = useMemo(() => reportTotals(reportData ?? []), [reportData])
  const isBalanced = totals.debit.eq(totals.credit)

  return (
    <>
      {/* Trial Balance Header */}
      <CustomPageHeader title='Trial Balance' description='Ensure your books are balanced at a specific point in time'>
        {/* Hide buttons if there are no accounts made */}
        {areAccountsFound && (
          <Stack
            gap={2}
            direction={{ xs: 'column', sm: 'row' }}
            sx={{ width: { xs: '100%', sm: 'auto' }, flexShrink: 0 }}
          >
            <LocalizationProvider dateAdapter={AdapterDayjs}>
              <DatePicker
                label='As of date'
                value={selectedDate}
                onChange={setSelectedDate}
                onError={error => setHasDateError(error !== null)}
                disabled={isReportFetching}
                sx={{ width: { xs: '100%', sm: 210 }, '& .MuiPickersInputBase-root': { minHeight: 44 } }}
                slotProps={{ textField: { size: 'small' }, openPickerButton: { sx: { width: 44, height: 44 } } }}
              />
            </LocalizationProvider>
            <Button
              color='primary'
              variant='contained'
              onClick={report.generate}
              disabled={!date || isReportFetching || report.exporting}
              sx={{ minHeight: 44 }}
            >
              Generate
            </Button>
          </Stack>
        )}
      </CustomPageHeader>

      {!areAccountsFound ? (
        <NoReportAccounts description='Set up at least one posting account to generate a trial balance.' />
      ) : !reportData ? (
        <ReportNotice report={report} />
      ) : (
        <Stack gap={5} direction='column' alignItems='stretch' justifyContent='flex-start'>
          <ReportNotice report={report} />
          <AppliedHeader
            ready={report.ready}
            companyName={companyName}
            reportType='Trial Balance'
            dateText={dateText}
            isLoading={false}
            handleDownload={report.download}
            exporting={report.exporting}
            handlePrint={report.print}
            status={{ label: isBalanced ? 'Balanced' : 'Out of balance', color: isBalanced ? 'success' : 'error' }}
          />

          <ReportSummaryCards
            loading={false}
            items={[
              {
                label: 'Posting Accounts',
                value: reportData?.length ?? 0,
                icon: 'bx-list-ul',
                tone: 'primary',
                caption: 'Accounts included in this trial balance'
              },
              {
                label: 'Total Debit',
                value: formatReportMoney(totals.debit),
                icon: 'bx-down-arrow-circle',
                tone: 'info'
              },
              {
                label: 'Total Credit',
                value: formatReportMoney(totals.credit),
                icon: 'bx-up-arrow-circle',
                tone: 'success'
              }
            ]}
          />

          <PrintableReportFrame
            company={companySettings}
            fallbackCompanyName={companyName}
            documentTitle='Trial Balance'
            subtitle={dateText}
          >
            <CurrencyReview message={report.currencyReview} />
            {!isBalanced && (
              <Alert severity='error' sx={{ mb: 2 }}>
                Out of balance. Debits minus credits: {formatReportMoney(totals.debit.minus(totals.credit))}.
              </Alert>
            )}
            <TrialBalanceReportBody
              data={reportData}
              isLoading={false}
              handleViewingTransaction={setAccountToView}
            />
          </PrintableReportFrame>
        </Stack>
      )}

      {/* Account Transaction Modal */}
      <AccountTransactionsModal
        open={report.ready && !!accountToView && !!reportData?.includes(accountToView)}
        onClose={() => setAccountToView(null)}
        account={accountToView}
        date={headerDate}
      />
    </>
  )
}

export default function TrialBalancePage() {
  return <ReportScope page={TrialBalance} />
}
