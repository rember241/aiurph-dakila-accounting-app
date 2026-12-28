import { useLayoutEffect, useRef, useState } from 'react'

import { useMutation } from '@tanstack/react-query'
import { isAxiosError } from 'axios'

import Alert from '@mui/material/Alert'
import Button from '@mui/material/Button'
import Chip from '@mui/material/Chip'
import LinearProgress from '@mui/material/LinearProgress'
import MenuItem from '@mui/material/MenuItem'
import Pagination from '@mui/material/Pagination'
import Paper from '@mui/material/Paper'
import Stack from '@mui/material/Stack'
import Table from '@mui/material/Table'
import TableBody from '@mui/material/TableBody'
import TableCell from '@mui/material/TableCell'
import TableContainer from '@mui/material/TableContainer'
import TableHead from '@mui/material/TableHead'
import TableRow from '@mui/material/TableRow'
import TextField from '@mui/material/TextField'
import Typography from '@mui/material/Typography'

import CustomDrawer from '@components/app/Accounting/CustomDrawer'
import downloadReport from '@/utils/downloadReport'
import { accessDenied, reportAccessGuidance, useLedgerReview } from '@/features/(protected)/accounting/reports/useReportAccess'
import { reportReviewGuidance } from '@/features/(protected)/accounting/reports/report-date-review'
import { formatReportMoney as formatAmount } from '@/features/(protected)/accounting/reports/report-money'
import { CurrencyReview } from '@components/app/Accounting/LedgerUnits'

import {
  downloadFundActivity,
  fundSourceError
} from '@/features/(protected)/accounting/setup/fund-sources/api/fund-sources.api'
import { useFundSourceActivityQuery } from '@/features/(protected)/accounting/setup/fund-sources/api/fund-sources.queries'
import type { FundSourceColumn } from '@/features/(protected)/accounting/setup/fund-sources/model/fund-sources.types'

type FundSourceActivityDrawerProps = {
  fundSource: FundSourceColumn | null
  open: boolean
  onClose: () => void
}

export function fundLineLabels(
  filtered: boolean,
  selected: { code: string; name: string } | undefined,
  page: number,
  hasDateFilter: boolean
) {
  return {
    account: selected ? `${selected.code} · ${selected.name}` : filtered ? 'Filtered account' : 'All accounts',
    empty: page > 1
      ? 'No journal lines on this page. Choose an earlier page.'
      : filtered
        ? 'No posted lines for this account in the selected period.'
        : hasDateFilter
          ? 'No posted entries for this fund in the selected period.'
          : 'This fund has no posted journal activity yet.'
  }
}

export function FundOfflineNotice({ cached }: { cached: boolean }) {
  return (
    <Alert severity='warning'>
      Offline. Waiting for a connection.
      {cached && ' Showing the last successful result. It may be stale.'} Export is unavailable.
    </Alert>
  )
}

/**
 * Read-only posted activity for one fund source.
 *
 * The labels here are deliberate: this is movement, never a fund balance,
 * fund equity, available cash or a statutory report.
 */
export default function FundSourceActivityDrawer({ fundSource, open, onClose }: FundSourceActivityDrawerProps) {
  const [dateFrom, setDateFrom] = useState('')
  const [dateTo, setDateTo] = useState('')
  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(10)

  const [lineAccountId, setLineAccountId] = useState<string>()
  const dateRangeError = !!dateFrom && !!dateTo && dateFrom > dateTo

  const download = useRef<AbortController | null>(null)
  const heading = useRef<HTMLHeadingElement>(null)
  const focusLines = useRef(false)
  const [csvReview, setCsvReview] = useState<{ message: string; at: number }>()

  const activity = useFundSourceActivityQuery(open && !dateRangeError ? (fundSource?.id ?? null) : null, {
    lineAccountId,
    dateFrom: dateFrom || undefined,
    dateTo: dateTo || undefined,
    page,
    perPage
  })

  const csv = useMutation({
    retry: false,
    networkMode: 'always',
    mutationFn: async ({ id, signal }: { id: string; signal: AbortSignal }) => {
      if (signal.aborted || !activity.data || !activity.current()) return

      return downloadFundActivity(id, dateFrom, dateTo, activity.companyId, activity.data.version, signal)
    },
    onError: (error, { signal }) => {
      const message = reportReviewGuidance(error)

      if (!signal.aborted && message) setCsvReview({ message, at: Date.now() })
    }
  })

  const denied = activity.denied || accessDenied(csv.error)
  const review = useLedgerReview(activity, csvReview)
  const staleCsv = !review && isAxiosError(csv.error) && csv.error.response?.status === 409
  const data = denied || review ? undefined : activity.data

  useLayoutEffect(() => () => download.current?.abort(), [
    activity.scope, activity.fetchStatus, activity.isError, data, open, fundSource?.id,
    dateFrom, dateTo, lineAccountId, page, perPage
  ])

  const rows = data?.lines.data ?? []
  const meta = data?.lines.meta
  const selected = data?.accounts?.find(account => account.id === lineAccountId)
  const hasDateFilter = !!dateFrom || !!dateTo
  const labels = fundLineLabels(!!lineAccountId, selected, page, hasDateFilter)

  useLayoutEffect(() => {
    if (!focusLines.current || activity.isFetching) return
    focusLines.current = false
    heading.current?.focus()
  }, [activity.isFetching, page, lineAccountId, perPage])

  const updateDate = (setter: (value: string) => void, value: string) => {
    focusLines.current = false
    setLineAccountId(undefined)
    download.current?.abort()
    setCsvReview(undefined)
    csv.reset()
    setter(value)
    setPage(1)
  }

  const close = () => {
    download.current?.abort()
    onClose()
  }

  const showAll = lineAccountId && (
    <Button
      onClick={() => {
        focusLines.current = true
        download.current?.abort()
        setLineAccountId(undefined)
        setPage(1)
      }}
    >
      Show all lines
    </Button>
  )

  if (denied) {
    return (
      <CustomDrawer open={open} onClose={close} title='Fund Activity' width='min(920px, 100vw)'>
        {activity.checking ? <LinearProgress aria-label='Checking fund access' /> : <Alert severity='error'>{reportAccessGuidance}</Alert>}
      </CustomDrawer>
    )
  }

  return (
    <CustomDrawer
      allowDismiss
      width='min(920px, 100vw)'
      open={open}
      onClose={close}
      title='Fund Activity'
      subtitle={fundSource ? `${fundSource.name} · posted journal activity` : 'Posted journal activity'}
    >
      <Stack spacing={3} sx={{ p: 4, '& .MuiTableCell-root': { verticalAlign: 'middle', py: 1 } }}>
        <Alert severity='info' icon={<i className='bx bx-info-circle' />}>
          <Typography variant='subtitle2'>Activity, not a balance</Typography>
          <Typography variant='body2'>
            Movements in the selected period from posted journal entries. This is not available cash, fund equity, a
            fund balance, budget, or a statutory report.
          </Typography>
        </Alert>

        <Stack direction='row' spacing={1} alignItems='center' flexWrap='wrap' useFlexGap>
          <Typography variant='h6'>{data?.fundSource.name ?? fundSource?.name ?? 'Fund source'}</Typography>
          {data && (
            <Chip
              size='small'
              variant='tonal'
              color={data.fundSource.status === 'active' ? 'success' : 'default'}
              label={data.fundSource.status.toUpperCase()}
            />
          )}
          {data?.fundSource.archived && (
            <Chip
              size='small'
              variant='tonal'
              color='warning'
              icon={<i className='bx bx-archive' />}
              label='Archived'
            />
          )}
        </Stack>

        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} alignItems={{ sm: 'center' }}>
          <TextField
            fullWidth
            size='small'
            type='date'
            label='From'
            value={dateFrom}
            onChange={event => updateDate(setDateFrom, event.target.value)}
            slotProps={{ inputLabel: { shrink: true } }}
          />
          <TextField
            fullWidth
            size='small'
            type='date'
            label='To'
            value={dateTo}
            error={dateRangeError}
            helperText={dateRangeError ? 'From must be on or before To' : undefined}
            onChange={event => updateDate(setDateTo, event.target.value)}
            slotProps={{ inputLabel: { shrink: true } }}
          />
          <Button
            color='secondary'
            sx={{ flexShrink: 0 }}
            disabled={!hasDateFilter}
            onClick={() => {
              updateDate(setDateFrom, '')
              setDateTo('')
              setPage(1)
            }}
          >
            Clear
          </Button>
        </Stack>

        {activity.isFetching && <LinearProgress aria-label='Loading posted activity' />}

        {activity.isPaused && !review && <FundOfflineNotice cached={!!data} />}
        {(activity.isError || review || staleCsv) && (
          <Alert
            severity='error'
            action={
              <Button
                color='inherit'
                size='small'
                disabled={activity.fetchStatus !== 'idle' || dateRangeError}
                onClick={async () => {
                  const fresh = await activity.refetch()

                  if (fresh.isSuccess && fresh.fetchStatus === 'idle') {
                    setCsvReview(undefined)
                    csv.reset()
                  }
                }}
              >
                Retry
              </Button>
            }
          >
            {review ?? (staleCsv
                ? 'Fund activity changed. Refresh before downloading.'
                : fundSourceError(activity.error, 'Unable to load fund activity.'))}
            {data && !activity.isPaused && ' Showing the last successful result. It may be stale. Export is unavailable.'}
          </Alert>
        )}

        {!data && showAll}
        {data && (
          <>
            <CurrencyReview message={data.currencyReview} code={data.currencyCode} />
            <Paper variant='outlined' sx={{ p: 3 }}>
              <Typography variant='subtitle2'>
                All accounts · {data.totals.entryCount} posted entries · {data.totals.lineCount} lines
              </Typography>
              <Stack direction='row' gap={3} flexWrap='wrap' sx={{ fontVariantNumeric: 'tabular-nums' }}>
                <Typography>Debit {formatAmount(data.totals.debit)}</Typography>
                <Typography>Credit {formatAmount(data.totals.credit)}</Typography>
                <Typography>Net (D−C) {formatAmount(data.totals.netActivity)}</Typography>
              </Stack>
              <Typography variant='caption' color='text.secondary'>
                Totals cover all pages of posted activity in the selected period. Draft and void entries are excluded.
              </Typography>
            </Paper>

            {data.unassigned.entryCount > 0 && (
              <Alert severity='warning'>
                <Typography variant='subtitle2'>Unassigned entries in this period</Typography>
                <Typography variant='body2'>
                  {data.unassigned.entryCount} {data.unassigned.entryCount === 1 ? 'entry has' : 'entries have'} no valid
                  company fund. Debit {formatAmount(data.unassigned.debit)} · Credit {formatAmount(data.unassigned.credit)}.
                  They are shown separately and are not included in this fund&apos;s totals.
                </Typography>
              </Alert>
            )}

            <Stack direction='row' justifyContent='space-between' alignItems='center' flexWrap='wrap' gap={2}>
              <Typography variant='h6'>Fund activity by account</Typography>
              {data.accounts && (
                <Button
                  variant='outlined'
                  disabled={csv.isPending || staleCsv || activity.isPaused || !activity.current()}
                  onClick={() => {
                    if (staleCsv || !activity.current() || (download.current && !download.current.signal.aborted)) return
                    const controller = new AbortController()

                    download.current = controller
                    csv.mutate({ id: data.fundSource.id, signal: controller.signal }, {
                      onSettled: () => {
                        if (download.current === controller) download.current = null
                      },
                      onSuccess: blob => {
                        if (blob && !controller.signal.aborted && activity.current()) {
                          downloadReport(blob, `fund-activity-${dateFrom}-${dateTo}.csv`)
                        }
                      }
                    })
                  }}
                >
                  {csv.isPending ? 'Exporting…' : 'Export all accounts (CSV)'}
                </Button>
              )}
            </Stack>
            {csv.isError && !staleCsv && <Alert severity='error'>CSV download failed. Please try again.</Alert>}
            {!data.accounts ? (
              <Typography color='text.secondary'>
                Choose both dates to group and export posted activity by account.
              </Typography>
            ) : data.accounts.length === 0 ? (
              <Typography>No posted activity in this period.</Typography>
            ) : (
              <>
                <Typography variant='body2'>
                  Select an account to view its journal lines. Totals and CSV include all accounts for both dates and
                  the days between.
                </Typography>
                <TableContainer component={Paper} role='region' tabIndex={0} aria-label='Period accounts' sx={{ maxHeight: 300 }}>
                  <Table size='small' stickyHeader aria-label='Period activity by account'>
                    <TableHead>
                      <TableRow>
                        <TableCell>Account</TableCell>
                        <TableCell align='right'>Debit</TableCell>
                        <TableCell align='right'>Credit</TableCell>
                      </TableRow>
                    </TableHead>
                    <TableBody>
                      {data.accounts.map(account => (
                        <TableRow key={account.id} selected={account.id === lineAccountId}>
                          <TableCell>
                            <Button
                              sx={{ textAlign: 'left' }}
                              onClick={() => {
                                focusLines.current = lineAccountId !== account.id || page !== 1
                                download.current?.abort()
                                setLineAccountId(account.id)
                                setPage(1)
                              }}
                            >
                              {account.code} · {account.name}
                            </Button>
                          </TableCell>
                          <TableCell align='right'>{formatAmount(account.debit)}</TableCell>
                          <TableCell align='right'>{formatAmount(account.credit)}</TableCell>
                        </TableRow>
                      ))}
                    </TableBody>
                  </Table>
                </TableContainer>
              </>
            )}
            <Stack direction='row' alignItems='center' justifyContent='space-between' flexWrap='wrap'>
              <Typography ref={heading} component='h3' tabIndex={-1} variant='h6' aria-live='polite'>
                Journal lines · {labels.account} · Page {page}
              </Typography>
              {showAll}
            </Stack>
            <Paper variant='outlined' sx={{ borderRadius: 3, overflow: 'hidden' }}>
              <TableContainer role='region' tabIndex={0} aria-label='Fund journal lines' sx={{ maxHeight: 420 }}>
                <Table size='small' stickyHeader aria-label='Fund activity by journal'>
                  <TableHead>
                    <TableRow>
                      <TableCell>Date</TableCell>
                      <TableCell>Journal</TableCell>
                      <TableCell>Account</TableCell>
                      <TableCell>Description</TableCell>
                      <TableCell align='right'>Debit</TableCell>
                      <TableCell align='right'>Credit</TableCell>
                    </TableRow>
                  </TableHead>
                  <TableBody>
                    {rows.map(row => (
                      <TableRow key={row.lineId} hover>
                        <TableCell sx={{ whiteSpace: 'nowrap' }}>{row.date}</TableCell>
                        <TableCell>
                          <Typography variant='body2' sx={{ fontWeight: 600 }}>
                            {row.journalNumber}
                          </Typography>
                          {row.referenceNumber && (
                            <Typography variant='caption' color='text.secondary'>
                              {row.referenceNumber}
                            </Typography>
                          )}
                        </TableCell>
                        <TableCell>
                          <Typography variant='body2'>{row.accountCode}</Typography>
                          <Typography variant='caption' color='text.secondary'>
                            {row.accountName}
                          </Typography>
                        </TableCell>
                        <TableCell>{row.description || '—'}</TableCell>
                        <TableCell align='right' sx={{ whiteSpace: 'nowrap' }}>
                          {row.type === 'debit' ? formatAmount(row.amount) : '—'}
                        </TableCell>
                        <TableCell align='right' sx={{ whiteSpace: 'nowrap' }}>
                          {row.type === 'credit' ? formatAmount(row.amount) : '—'}
                        </TableCell>
                      </TableRow>
                    ))}

                    {!rows.length && (
                      <TableRow>
                        <TableCell colSpan={6}>
                          <Stack alignItems='center' spacing={1} sx={{ py: 5, textAlign: 'center' }}>
                            <i className='bx bx-receipt' style={{ fontSize: 32 }} />
                            <Typography variant='subtitle1'>No journal lines to show</Typography>
                            <Typography variant='body2' color='text.secondary'>
                              {labels.empty}
                            </Typography>
                          </Stack>
                        </TableCell>
                      </TableRow>
                    )}
                  </TableBody>
                </Table>
              </TableContainer>

              {meta && (
                <Stack direction='row' flexWrap='wrap' alignItems='center' justifyContent='space-between' gap={2} p={3}>
                  <Stack direction='row' alignItems='center' gap={3}>
                    <TextField
                      label='Rows per page'
                      select
                      size='small'
                      sx={{ minWidth: 124 }}
                      value={perPage}
                      onChange={event => {
                        focusLines.current = true
                        download.current?.abort()
                        setPerPage(Number(event.target.value))
                        setPage(1)
                      }}
                    >
                      {[5, 10, 20, 30, 50].map(size => <MenuItem key={size} value={size}>{size}</MenuItem>)}
                    </TextField>
                    <Typography variant='body2'>
                      {rows.length ? `${(page - 1) * perPage + 1}–${(page - 1) * perPage + rows.length}` : '0'} of {meta.total}
                    </Typography>
                  </Stack>
                  <Pagination
                    aria-label='Journal line pages'
                    size='small'
                    page={page}
                    count={meta.last_page}
                    siblingCount={0}
                    showFirstButton
                    showLastButton
                    onChange={(_, next) => {
                      focusLines.current = next !== page
                      download.current?.abort()
                      setPage(Math.min(next, meta.last_page))
                    }}
                  />
                </Stack>
              )}
            </Paper>
          </>
        )}
      </Stack>
    </CustomDrawer>
  )
}
