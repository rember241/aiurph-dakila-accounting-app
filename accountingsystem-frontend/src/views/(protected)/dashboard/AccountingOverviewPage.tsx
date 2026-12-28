'use client'

import Link from 'next/link'

import Alert from '@mui/material/Alert'
import Button from '@mui/material/Button'
import Grid from '@mui/material/Grid'
import Stack from '@mui/material/Stack'
import Typography from '@mui/material/Typography'
import { format, parseISO } from 'date-fns'

import CustomPageHeader from '@components/app/CustomPageHeader'
import { LedgerUnits } from '@components/app/Accounting/LedgerUnits'
import { formatReportMoney as amount, ReportDecimal } from '@/features/(protected)/accounting/reports/report-money'
import { reportAccessGuidance, useLedgerReview } from '@/features/(protected)/accounting/reports/useReportAccess'

import { RankedAccounts } from './components/RankedAccounts'
import { DashboardChart } from './components/DashboardChart'
import { DashboardKpiCard } from './components/DashboardKpiCard'
import { DashboardQuickActions } from './components/DashboardQuickActions'
import { useAccountingOverview } from './hooks/useAccountingOverview'
import type { DashboardMonth } from './hooks/useAccountingOverview'

const ledgerHref = '/accounting/books/ledger'

export function AccountingOverviewPage() {
  const { metrics, today, canAny, denied, checking } = useAccountingOverview()
  const review = useLedgerReview(metrics)

  if (checking) return <Typography role='status'>Checking accounting access…</Typography>
  if (denied) return <Alert severity='error'>{reportAccessGuidance}</Alert>

  const data = review ? undefined : metrics.data
  const months = data?.months ?? []
  const current = months.at(-1)
  const previous = months.at(-2)

  const cashChange =
    current?.cashBalance != null && previous?.cashBalance != null
      ? new ReportDecimal(current.cashBalance).minus(previous.cashBalance)
      : null

  const labels = months.map(({ month }) => format(parseISO(`${month}-01`), 'MMM yy'))
  const monthLabel = format(today, 'MMMM yyyy')
  const dateLabel = format(today, 'MMM d, yyyy')
  const chartState = { labels, loading: metrics.isPending, asOf: dateLabel }

  const trend = (key: Exclude<keyof DashboardMonth, 'month'>) =>
    months.map(month => month[key])

  return (
    <Stack spacing={5}>
      <CustomPageHeader title='Business overview'>
        <Button
          component={Link}
          href={ledgerHref}
          color='secondary'
          variant='outlined'
          size='small'
          startIcon={<i className='bx-book-open' />}
        >
          Open General Ledger
        </Button>
      </CustomPageHeader>
      <DashboardQuickActions canAny={canAny} />
      {!review && (
        <Typography variant='body2' color='text.secondary'>
          Posted through {dateLabel} · <LedgerUnits />
        </Typography>
      )}

      {(metrics.isError || review) && (
        <Alert
          severity='error'
          action={
            <Button color='inherit' onClick={() => void metrics.refetch()}>
              Retry
            </Button>
          }
        >
          {review ?? 'The dashboard could not load the latest ledger figures.'}
          {data && ' Showing the last successful result. It may be stale.'}
        </Alert>
      )}

      {!review && <Grid container spacing={4}>
        <Grid size={{ xs: 12, lg: 5 }}>
          <DashboardChart
            icon='bx-wallet'
            title='Cash balance'
            subtitle={`Cash and bank accounts · ${monthLabel}`}
            type='area'
            series={[{ name: 'Cash balance', tone: 'info', data: trend('cashBalance') }]}
            emptyMessage={
              metrics.isError ? 'Cash balance unavailable.' : 'No cash or bank accounts are classified in the ledger.'
            }
            {...chartState}
          >
            {cashChange != null && previous && (
              <Typography variant='body2' color='text.secondary'>
                {cashChange.isZero()
                  ? 'Unchanged'
                  : `${cashChange.gt(0) ? 'Up' : 'Down'} ${amount(cashChange.abs())}`}{' '}
                since the {format(parseISO(`${previous.month}-01`), 'MMMM')} close
              </Typography>
            )}
          </DashboardChart>
        </Grid>

        <Grid size={{ xs: 12, lg: 7 }}>
          <DashboardChart
            icon='bx-bar-chart-alt-2'
            title='Income and expenses'
            subtitle='Monthly activity · Current month to date'
            type='bar'
            series={[
              { name: 'Income', tone: 'success', data: trend('totalIncome') },
              { name: 'Expenses', tone: 'warning', data: trend('totalExpenses') }
            ]}
            emptyMessage='Income and expense history unavailable.'
            {...chartState}
          />
        </Grid>

        {(
          [
            { title: 'Net profit', key: 'netProfit', tone: 'primary' },
            { title: 'Total income', key: 'totalIncome', tone: 'success' },
            { title: 'Total expenses', key: 'totalExpenses', tone: 'warning' }
          ] as const
        ).map(({ title, key, tone }) => (
          <Grid key={key} size={{ xs: 12, sm: 6, lg: 3 }}>
            <DashboardKpiCard
              title={title}
              value={amount(current?.[key])}
              caption={`${monthLabel} to date`}
              tone={tone}
              trend={months.map(month => Number(month[key]))}
            />
          </Grid>
        ))}

        <Grid size={{ xs: 12, sm: 6, lg: 3 }}>
          <DashboardKpiCard
            title='Net profit margin'
            value={
              current && Number(current.totalIncome) > 0
                ? new Intl.NumberFormat(undefined, { style: 'percent', maximumFractionDigits: 1 }).format(
                    Number(current.netProfit) / Number(current.totalIncome)
                  )
                : '—'
            }
            caption={`${monthLabel} to date`}
            tone='info'
            trend={[]}
          />
        </Grid>

        {(
          [
            { key: 'totalIncome', title: 'Top 10 income accounts', icon: 'bx-trending-up' },
            { key: 'totalExpenses', title: 'Top 10 expenses', icon: 'bx-receipt' }
          ] as const
        ).map(({ key, title, icon }) => (
          <Grid key={key} size={{ xs: 12, md: 6 }}>
            <RankedAccounts
              title={title}
              icon={icon}
              period={monthLabel}
              rows={data?.rankings?.[key]}
              loading={metrics.isPending}
            />
          </Grid>
        ))}

        <Grid size={{ xs: 12, lg: 5 }}>
          <DashboardChart
            icon='bx-line-chart'
            title='Net profit trend'
            subtitle='Income less expenses · Current month to date'
            type='area'
            series={[{ name: 'Net profit', tone: 'primary', data: trend('netProfit') }]}
            emptyMessage='Net profit history unavailable.'
            {...chartState}
          />
        </Grid>

        <Grid size={{ xs: 12, lg: 7 }}>
          <DashboardChart
            icon='bx-transfer'
            title='Ledger receivables and payables'
            subtitle='Month-end balances through today. Payables include tax and other accounts classified as payable.'
            type='bar'
            series={[
              { name: 'Receivables', tone: 'info', data: trend('receivables') },
              { name: 'Payables', tone: 'error', data: trend('payables') }
            ]}
            emptyMessage={
              metrics.isError
                ? 'Receivables and payables unavailable.'
                : 'No receivable or payable accounts are classified in the ledger.'
            }
            {...chartState}
          />
        </Grid>
      </Grid>}
    </Stack>
  )
}
