'use client'

import { useState } from 'react'

import { Alert, Button, LinearProgress, Paper, Stack, TextField, Typography } from '@mui/material'
import dayjs from 'dayjs'

import CustomPageHeader from '@components/app/CustomPageHeader'
import DatePresets from '@components/app/Accounting/DatePresets'
import { reportDates } from '@components/app/Accounting/reportDates'
import {
  downloadOverview,
  fetchOverview,
  type Filters,
  type PositionField
} from '@/features/(protected)/accounting/reports/fund-overview/api'
import { checkedDownload } from '@/features/(protected)/accounting/reports/report-request'
import { useSubmittedReport } from '@/features/(protected)/accounting/reports/useSubmittedReport'
import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import { CurrencyReview, ReportNotice, ReportScope, type ReportProps } from '../ReportScope'
import FundDetail from './FundDetail'
import FundOverviewPrint from './FundOverviewPrint'
import FundPositions from './FundPositions'
import PositionSummary from './PositionSummary'

function period(from: dayjs.Dayjs, to: dayjs.Dayjs): Filters {
  return { date_from: from.format('YYYY-MM-DD'), date_to: to.format('YYYY-MM-DD') }
}

export function FundOverview({ companyId, companyName }: Pick<ReportProps, 'companyId' | 'companyName'>) {
  const [draft, setDraft] = useState(() => period(...reportDates('This month')))
  const [selected, setSelected] = useState<{ id: string; field: PositionField; version: string } | null>(null)

  const report = useSubmittedReport(
    'fundOverview',
    companyId,
    draft,
    true,
    (filters, context) => fetchOverview(context.companyId, filters, context.signal),
    (filters, snapshot, context) =>
      checkedDownload(
        filters,
        snapshot,
        () => downloadOverview(context.companyId, filters, snapshot.version, context.signal),
        applied => fetchOverview(context.companyId, applied, context.signal)
      )
  )

  const { applied, ready, exporting } = report
  const snapshot = !report.error && report.data?.data.companyId === companyId ? report.data : undefined
  const data = snapshot?.data

  const selectedFund = selected && selected.version === snapshot?.version
    ? data?.funds.find(fund => fund.id === selected.id)
    : undefined

  const invalid = !draft.date_from || !draft.date_to || draft.date_from > draft.date_to
  const changed = applied && (draft.date_from !== applied.date_from || draft.date_to !== applied.date_to)

  const dates = applied
    ? `${dayjs(applied.date_from).format('D MMM YYYY')} – ${dayjs(applied.date_to).format('D MMM YYYY')}`
    : ''

  return (
    <Stack
      gap={4}
      sx={{
        minWidth: 0,
        displayPrint: ready && !exporting ? 'flex' : 'none',
        fontVariantNumeric: 'tabular-nums',
        overflowWrap: 'anywhere',
        '& .MuiButtonBase-root': { minHeight: 44, minWidth: 44 },
        '& .MuiInputBase-input': { minHeight: 44, boxSizing: 'border-box' },
        '& .Mui-focusVisible, & .MuiInputBase-root:focus-within': {
          outline: '2px solid var(--primary-action-color, currentColor)',
          outlineOffset: 2
        }
      }}
    >
      <CustomPageHeader
        title='Fund Overview'
        description={
          <span aria-live='polite'>
            {companyName}
            {data && applied && ` · ${dates} · ${data.currency}`}
          </span>
        }
      >
        <Button
          variant='outlined'
          color='secondary'
          startIcon={<i className='bx-printer' aria-hidden />}
          disabled={!ready || !data || exporting}
          onClick={report.print}
        >
          Print
        </Button>
        <Button
          variant='outlined'
          startIcon={<i className='bx-download' aria-hidden />}
          sx={{ color: 'var(--primary-action-color)' }}
          disabled={!ready || !data || exporting}
          onClick={() => report.download?.('csv')}
        >
          {exporting ? 'Exporting positions…' : 'Export positions (CSV)'}
        </Button>
      </CustomPageHeader>

      <Paper
        component='form'
        variant='outlined'
        aria-label='Report dates'
        onSubmit={event => {
          event.preventDefault()
          if (invalid || report.busy || exporting) return
          setSelected(null)
          report.generate()
        }}
        sx={{ display: 'flex', flexWrap: 'wrap', alignItems: 'center', p: { xs: 3, sm: 4.5 }, gap: 3, borderRadius: 3 }}
      >
        <DatePresets
          options={['This month', 'Last month', 'Year to date']}
          start={dayjs(draft.date_from)}
          end={dayjs(draft.date_to)}
          onSelect={(from, to) => setDraft(period(from, to))}
        />
        {(['date_from', 'date_to'] as const).map(key => (
          <TextField
            key={key}
            label={key === 'date_from' ? 'From' : 'To'}
            type='date'
            size='small'
            required
            value={draft[key]}
            error={!draft[key] || (key === 'date_to' && invalid)}
            slotProps={{ inputLabel: { shrink: true }, htmlInput: { max: '9999-12-31' } }}
            onChange={event => {
              setDraft({ ...draft, [key]: event.target.value })
            }}
            sx={{ minWidth: 0, flex: '1 1 144px', maxWidth: { md: 200 } }}
          />
        ))}
        <Button
          type='submit'
          variant='contained'
          disabled={invalid || report.busy || exporting}
          sx={{ marginInlineStart: 'auto', width: { xs: '100%', sm: 'auto' } }}
        >
          Generate report
        </Button>
        {invalid ? (
          <Typography variant='body2' role='alert' sx={{ width: '100%' }}>
            Enter both dates with From on or before To.
          </Typography>
        ) : changed && data && !report.busy ? (
          <Typography variant='body2' role='status' sx={{ width: '100%' }}>
            Generate the report to apply these dates. The figures, printout and CSV still use the period shown above.
          </Typography>
        ) : null}
      </Paper>

      {report.busy && !report.paused && <LinearProgress aria-label='Loading fund positions' />}
      {report.staleDownload ? (
        <Alert severity='warning'>The report changed. Generate it again to view details or export positions.</Alert>
      ) : report.error && !report.denied && !report.review ? (
        <Alert severity='error'>
          Could not load fund positions. Check your company access and dates, then generate again.
        </Alert>
      ) : (
        <ReportNotice report={report} />
      )}

      {data && snapshot && applied && (
        <>
          {snapshot.currencyReview && <CurrencyReview message={snapshot.currencyReview} />}
          {ready && !exporting && (
            <FundOverviewPrint
              companyName={companyName}
              dates={dates}
              data={data}
              currencyReview={snapshot.currencyReview}
            />
          )}
          <PositionSummary key={snapshot.version} data={data} />
          <FundPositions
            funds={data.funds}
            ready={ready}
            onOpen={(fund, field) => setSelected({ id: fund.id, field, version: snapshot.version })}
          />
          <Typography variant='body2' color='text.secondary'>
            Direct equity entries appear under Other changes. This report cannot identify transfers or detect missing or
            duplicate transfer entries.
          </Typography>
          {ready && selected && selectedFund && (
            <FundDetail
              fund={selectedFund}
              currency={data.currency}
              field={selected.field}
              companyId={companyId}
              filters={applied}
              version={snapshot.version}
              onClose={() => setSelected(null)}
              onReportError={report.rejectSnapshot}
            />
          )}
        </>
      )}
    </Stack>
  )
}

export default function FundOverviewPage() {
  const { can, isLoading } = useCurrentTenantAccess()

  if (isLoading) return <LinearProgress aria-label='Checking access' />
  if (!can(APP_ABILITIES.accountingRead))
    return <Alert severity='error'>You don’t have access to accounting reports.</Alert>

  return <ReportScope standalone page={FundOverview} />
}
