'use client'

import { useMemo, useRef, useState } from 'react'

import {
  Alert,
  Button,
  CircularProgress,
  Dialog,
  DialogContent,
  DialogTitle,
  MenuItem,
  Pagination,
  Paper,
  Stack,
  Tab,
  Tabs,
  Typography
} from '@mui/material'
import { isAxiosError } from 'axios'

import CustomPageHeader from '@components/app/CustomPageHeader'
import CustomTable from '@components/app/CustomTable'
import CustomTextField from '@core/components/mui/TextField'
import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import { useSetupReadCompanyId } from '@/features/(protected)/accounting/setup/setup-company'
import { extractLaravelErrorMessage } from '@/lib/axios/auth/laravel-browser-client'
import {
  useAccountingPeriodsQuery,
  useFiscalYearsQuery,
  usePeriodManagementKpiQuery
} from '@/features/(protected)/accounting/setup/period-management/api/period-management.queries'
import type {
  AccountingPeriod,
  AccountingPeriodsResponse,
  FiscalYear,
  FiscalYearStatus,
  PeriodStatus
} from '@/features/(protected)/accounting/setup/period-management/models/period-management.types'
import {
  reasonSchema,
  type CreateFiscalYearSubmitValues
} from '@/features/(protected)/accounting/setup/period-management/models/period-management.schema'
import { canSetCurrent } from '@/features/(protected)/accounting/setup/period-management/utils/closure'
import AccountingPeriodKPI from './components/AccountingPeriodKPI'
import AccountingPeriodTableActions from './components/AccountingPeriodTableActions'
import AccountingPeriodForm from './components/AccountingPeriodForm'
import AccountingPeriodSettingsForm from './components/AccountingPeriodSettingsForm'
import FiscalYearSettingsForm from './components/FiscalYearSettingsForm'
import getFiscalYearsTableColumns from './components/FiscalYearsColumns'
import getPeriodsTableColumns from './components/PeriodsColumns'
import { useAccountingPeriodController } from './useAccountingPeriodController'

type Action =
  | { type: 'period'; period: AccountingPeriod }
  | { type: 'edit' | 'delete' | 'current'; year: FiscalYear }
  | { type: 'create'; draft?: CreateFiscalYearSubmitValues }

const titles = {
  period: 'Period settings',
  edit: 'Fiscal year settings',
  delete: 'Delete fiscal year',
  current: 'Set current fiscal year',
  create: 'New fiscal year'
}

export default function AccountingPeriodPage() {
  const companyId = useSetupReadCompanyId([APP_ABILITIES.periodRead])

  if (!companyId)
    return <Alert severity='info'>Period management requires access to a company calendar.</Alert>

  return <CompanyCalendar key={companyId} />
}

function CompanyCalendar() {
  const { can } = useCurrentTenantAccess()
  const create = can(APP_ABILITIES.periodCreate)
  const write = can(APP_ABILITIES.periodWrite)
  const remove = can(APP_ABILITIES.periodDelete)

  const { createYear, setCurrentYear, updateFiscalYear, deleteFiscalYear, setPeriodStatus } =
    useAccountingPeriodController()

  const [action, setAction] = useState<Action | null>(null)
  const [dirty, setDirty] = useState(false)
  const [discard, setDiscard] = useState(false)
  const [confirmation, setConfirmation] = useState('')
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')
  const pending = useRef(false)
  const busy = [createYear, setCurrentYear, updateFiscalYear, deleteFiscalYear, setPeriodStatus].some(m => m.isPending)
  const [view, setView] = useState<'period' | 'fiscal_year'>('period')
  const showPeriods = view === 'period'
  const [periodSearch, setPeriodSearch] = useState('')
  const [yearSearch, setYearSearch] = useState('')
  const [periodStatus, setPeriodFilter] = useState<PeriodStatus | ''>('')
  const [yearStatus, setYearFilter] = useState<FiscalYearStatus | ''>('')
  const [selected, setSelected] = useState('')
  const [page, setPage] = useState(0)
  const [pageSize, setPageSize] = useState(10)
  const summary = usePeriodManagementKpiQuery()
  const options = useFiscalYearsQuery({ page: 0, pageSize: 100 }, showPeriods)
  const years = useFiscalYearsQuery({ page, pageSize, search: yearSearch, status: yearStatus }, !showPeriods)
  const choices = options.isError ? [] : (options.data?.data ?? [])
  const yearId = choices.find(y => y.id === selected)?.id ?? choices.find(y => y.is_current)?.id ?? choices[0]?.id ?? ''

  const periods = useAccountingPeriodsQuery<AccountingPeriodsResponse>(
    { fiscal_year_id: yearId, search: periodSearch, status: periodStatus, page, pageSize },
    { enabled: showPeriods && !!yearId && !options.isFetching }
  )

  const table = showPeriods ? periods : years
  const total = table.data?.total ?? 0
  const failed = showPeriods && options.isError ? options : table.isError ? table : null
  const loading = table.isFetching || (showPeriods && options.isFetching)

  // A status change or deletion can remove the last match on a filtered page.
  if (!loading && !failed && table.data && page > 0 && page * pageSize >= total) {
    setPage(Math.max(0, Math.ceil(total / pageSize) - 1))
  }

  const periodColumns = useMemo(
    () => getPeriodsTableColumns(write ? period => setAction({ type: 'period', period }) : undefined),
    [write]
  )

  const yearColumns = useMemo(
    () =>
      getFiscalYearsTableColumns({
        edit: write ? year => setAction({ type: 'edit', year }) : undefined,
        current: write ? year => setAction({ type: 'current', year }) : undefined,
        remove: remove ? year => setAction({ type: 'delete', year }) : undefined
      }),
    [write, remove]
  )

  const allowed =
    action?.type === 'delete' ? remove : action?.type === 'create' ? create && (!action.draft || write) : write

  const target = action?.type === 'current' ? action.year : action?.type === 'create' ? action.draft : null
  const reason = reasonSchema.safeParse(confirmation)

  const common = {
    'aria-label': showPeriods ? 'Accounting periods' : 'Fiscal years',
    paginationMode: 'server' as const,
    paginationModel: { page, pageSize },
    rowCount: total,
    disableRowSelectionOnClick: true,
    slots: { footer: () => null },
    sx: { p: { xs: 1, sm: 4 }, '& .MuiDataGrid-cell': { display: 'flex', alignItems: 'center' } }
  }

  function reset() {
    setAction(null)
    setConfirmation('')
    setError('')
    setDiscard(false)
    setDirty(false)
  }

  function close() {
    if (pending.current) return

    if (action?.type === 'create' && action.draft) {
      setAction({ type: 'create' })
      setConfirmation('')
      setError('')

      return
    }

    if (action?.type === 'create' && dirty) setDiscard(true)
    else reset()
  }

  async function submit(request: () => Promise<unknown>, message: string) {
    if (!allowed || pending.current) return
    pending.current = true
    setError('')
    setSuccess('')

    try {
      await request()
      reset()
      setSuccess(message)

      if (action?.type === 'delete' || action?.type === 'create' || action?.type === 'current') setSelected('')
    } catch (cause) {
      const fallback = 'Change not confirmed. Refresh the calendar before retrying.'

      setError(
        isAxiosError(cause) && cause.response?.status === 422 ? extractLaravelErrorMessage(cause, fallback) : fallback
      )
    } finally {
      pending.current = false
    }
  }

  function confirmCurrent() {
    if (!write || !reason.success) return

    if (action?.type === 'current' && canSetCurrent(action.year)) {
      void submit(
        () => setCurrentYear.mutateAsync({ id: action.year.id, reason: reason.data }),
        'Current fiscal year changed.'
      )
    } else if (action?.type === 'create' && create && action.draft) {
      const draft = action.draft

      void submit(
        () => createYear.mutateAsync({ ...draft, is_current: true, reason: reason.data }),
        'Fiscal year created and set current.'
      )
    }
  }

  return (
    <Stack gap={3} sx={{ minWidth: 0 }}>
      <CustomPageHeader title='Period Management' description='Manage fiscal years and posting periods' />
      {summary.isError ? (
        <Alert
          severity='error'
          action={
            <Button color='inherit' onClick={() => void summary.refetch()} disabled={summary.isFetching}>
              Retry
            </Button>
          }
        >
          Could not load the current fiscal year summary.
        </Alert>
      ) : summary.isFetching ? (
        <CircularProgress aria-label='Loading summary' size={24} />
      ) : (
        summary.data && <AccountingPeriodKPI kpi={summary.data} />
      )}
      {success && (
        <Alert severity='success' onClose={() => setSuccess('')}>
          {success}
        </Alert>
      )}
      {!write && !create && !remove && <Alert severity='info'>You have read-only access to this calendar.</Alert>}
      <Paper>
        <Tabs
          aria-label='Calendar view'
          value={view}
          onChange={(_, next) => {
            setView(next)
            setPage(0)
          }}
          variant='scrollable'
        >
          <Tab icon={<i className='bx-data' />} iconPosition='start' label='Periods' value='period' />
          <Tab icon={<i className='bx-layer' />} iconPosition='start' label='Fiscal Years' value='fiscal_year' />
        </Tabs>
        <AccountingPeriodTableActions
          viewMode={view}
          canCreateFiscalYear={create}
          onClick={() => setAction({ type: 'create' })}
          searchValue={showPeriods ? periodSearch : yearSearch}
          onSearchChange={value => {
            ;(showPeriods ? setPeriodSearch : setYearSearch)(value)
            setPage(0)
          }}
          fiscalStatusTypeValue={yearStatus}
          onFiscalStatusTypeChange={value => {
            setYearFilter(value)
            setPage(0)
          }}
          periodStatusTypeValue={periodStatus}
          onPeriodStatusTypeChange={value => {
            setPeriodFilter(value)
            setPage(0)
          }}
          selectedFiscalYearId={yearId}
          fiscalYearOptions={choices}
          onFiscalYearChange={value => {
            setSelected(value)
            setPage(0)
          }}
        />
        {failed ? (
          <Alert
            severity='error'
            action={
              <Button color='inherit' disabled={failed.isFetching} onClick={() => void failed.refetch()}>
                Retry
              </Button>
            }
          >
            Could not load {failed === periods ? 'periods' : 'fiscal years'}.
          </Alert>
        ) : loading ? (
          <Stack alignItems='center' p={6}>
            <CircularProgress aria-label='Loading calendar' />
          </Stack>
        ) : showPeriods && !yearId ? (
          <Alert severity='info'>No fiscal years available.</Alert>
        ) : (
          <>
            {showPeriods ? (
              <CustomTable {...common} rows={periods.data?.data ?? []} columns={periodColumns} />
            ) : (
              <CustomTable {...common} rows={years.data?.data ?? []} columns={yearColumns} />
            )}
            {total > 0 && (
              <Stack
                direction={{ xs: 'column', sm: 'row' }}
                gap={3}
                p={3}
                justifyContent='space-between'
                alignItems='center'
                flexWrap='wrap'
              >
                <Stack direction='row' alignItems='center' gap={3}>
                  <CustomTextField
                    label='Rows per page'
                    select
                    value={pageSize}
                    onChange={e => {
                      setPageSize(Number(e.target.value))
                      setPage(0)
                    }}
                  >
                    {[5, 10, 20, 30, 50].map(size => (
                      <MenuItem key={size} value={size}>
                        {size}
                      </MenuItem>
                    ))}
                  </CustomTextField>
                  <Typography variant='body2'>
                    {page * pageSize + 1}–{Math.min(total, (page + 1) * pageSize)} of {total}
                  </Typography>
                </Stack>
                <Pagination
                  aria-label='Calendar pages'
                  page={page + 1}
                  count={Math.ceil(total / pageSize)}
                  onChange={(_, next) => setPage(next - 1)}
                  siblingCount={0}
                  showFirstButton
                  showLastButton
                />
              </Stack>
            )}
          </>
        )}
      </Paper>
      {action && allowed && (
        <Dialog open fullWidth maxWidth='sm' onClose={close} aria-labelledby='calendar-title'>
          <DialogTitle id='calendar-title'>{target ? 'Confirm current fiscal year' : titles[action.type]}</DialogTitle>
          <DialogContent dividers>
            {error && !target && (
              <Alert severity='error' sx={{ mb: 3 }}>
                {error}
              </Alert>
            )}
            {action.type === 'period' && (
              <AccountingPeriodSettingsForm
                period={action.period}
                busy={busy}
                close={close}
                save={payload =>
                  void submit(
                    () => setPeriodStatus.mutateAsync({ id: action.period.id, payload }),
                    'Period status updated.'
                  )
                }
              />
            )}
            {action.type === 'edit' && (
              <FiscalYearSettingsForm
                year={action.year}
                busy={busy}
                close={close}
                save={payload =>
                  void submit(
                    () => updateFiscalYear.mutateAsync({ id: action.year.id, payload }),
                    'Fiscal year updated.'
                  )
                }
              />
            )}
            {action.type === 'delete' && (
              <Stack gap={4}>
                <Alert severity='warning'>
                  This permanently deletes {action.year.code} — {action.year.name} and all its periods.
                </Alert>
                <CustomTextField
                  label='Type delete to confirm'
                  disabled={busy}
                  value={confirmation}
                  onChange={e => setConfirmation(e.target.value)}
                />
                <Stack direction='row' justifyContent='flex-end' gap={2}>
                  <Button disabled={busy} onClick={close}>
                    Cancel
                  </Button>
                  <Button
                    variant='contained'
                    color='error'
                    disabled={busy || confirmation !== 'delete'}
                    onClick={() =>
                      void submit(() => deleteFiscalYear.mutateAsync(action.year.id), 'Fiscal year deleted.')
                    }
                  >
                    Confirm delete
                  </Button>
                </Stack>
              </Stack>
            )}
            {action.type === 'create' && (
              <div hidden={Boolean(target)}>
                <AccountingPeriodForm
                  canSetCurrent={write}
                  isSubmitting={busy}
                  onDiscard={close}
                  onDirtyChange={setDirty}
                  onSubmit={values => {
                    if (values.is_current) {
                      if (write) {
                        setError('')
                        setAction({ type: 'create', draft: values })
                      }

                      return
                    }

                    return submit(() => createYear.mutateAsync(values), 'Fiscal year created.')
                  }}
                />
              </div>
            )}
            {target && (
              <CurrentConfirmation
                target={target}
                creating={action.type === 'create'}
                busy={busy}
                error={error}
                confirmation={confirmation}
                setConfirmation={setConfirmation}
                confirm={confirmCurrent}
                cancel={close}
              />
            )}
          </DialogContent>
        </Dialog>
      )}
      {discard && (
        <Dialog open onClose={() => setDiscard(false)} aria-labelledby='discard-calendar'>
          <DialogTitle id='discard-calendar'>Discard unsaved fiscal year?</DialogTitle>
          <DialogContent>
            <Button onClick={() => setDiscard(false)}>Keep editing</Button>
            <Button color='error' onClick={reset}>
              Discard
            </Button>
          </DialogContent>
        </Dialog>
      )}
    </Stack>
  )
}

type ConfirmationProps = {
  target: FiscalYear | CreateFiscalYearSubmitValues
  creating: boolean
  busy: boolean
  error: string
  confirmation: string
  setConfirmation: (value: string) => void
  confirm: () => void
  cancel: () => void
}

function CurrentConfirmation({
  target,
  creating,
  busy,
  error,
  confirmation,
  setConfirmation,
  confirm,
  cancel
}: ConfirmationProps) {
  return (
    <Stack gap={4}>
      {error && <Alert severity='error'>{error}</Alert>}
      <Typography>
        {target.code} — {target.name} ({target.start_date.slice(0, 10)} – {target.end_date.slice(0, 10)})
      </Typography>
      <Alert severity='warning'>
        This opens the selected year and permanently closes every other open fiscal year and all its periods, including
        soft-closed periods. Posting there will stop. Final closures cannot be reversed. Prepared closed years that are
        not current are unaffected. Close each fund’s net earnings by journal before switching years.
      </Alert>
      <CustomTextField
        autoFocus
        required
        multiline
        label='Reason'
        disabled={busy}
        value={confirmation}
        onChange={e => setConfirmation(e.target.value)}
        slotProps={{ htmlInput: { maxLength: 500 } }}
        helperText={`${confirmation.length}/500`}
      />
      <Stack direction='row' gap={2} justifyContent='flex-end' flexWrap='wrap'>
        <Button onClick={cancel} disabled={busy}>
          Cancel
        </Button>
        <Button
          variant='contained'
          color='error'
          disabled={busy || !reasonSchema.safeParse(confirmation).success}
          onClick={confirm}
        >
          {creating ? 'Confirm create and set current' : 'Confirm set current'}
        </Button>
      </Stack>
    </Stack>
  )
}
