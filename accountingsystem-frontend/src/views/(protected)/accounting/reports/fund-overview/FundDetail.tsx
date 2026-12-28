import { useEffect, useId, useRef, useState } from 'react'

import {
  Alert,
  Box,
  Button,
  Dialog,
  DialogContent,
  DialogTitle,
  LinearProgress,
  Paper,
  Stack,
  Table,
  TableBody,
  TableCell,
  TableContainer,
  TableHead,
  Pagination,
  TableRow,
  TableSortLabel,
  TextField,
  ToggleButton,
  ToggleButtonGroup,
  Typography,
  useMediaQuery
} from '@mui/material'
import { useQuery } from '@tanstack/react-query'
import Decimal from 'decimal.js'

import { reportRejection } from '@/features/(protected)/accounting/reports/report-request'
import {
  fetchLines,
  money,
  type Filters,
  type Fund,
  type FundAccount,
  type PositionField,
  type Scope
} from '@/features/(protected)/accounting/reports/fund-overview/api'
import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'

type Props = {
  fund: Fund
  currency: string
  field: PositionField
  companyId: string
  filters: Filters
  version: string
  onClose: () => void
  onReportError: (error: unknown) => void
}

const scopes = { opening: 'Opening', period: 'Period', closing: 'Closing' }
const codes = new Intl.Collator('en', { numeric: true })

const groups = {
  all: { label: 'All accounts', types: [] },
  position: { label: 'Assets and liabilities', types: ['asset', 'liability'] },
  operating: { label: 'Income and expenses', types: ['revenue', 'expense'] },
  asset: { label: 'Assets', types: ['asset'] },
  liability: { label: 'Liabilities', types: ['liability'] },
  revenue: { label: 'Income', types: ['revenue'] },
  expense: { label: 'Expenses', types: ['expense'] },
  equity: { label: 'Equity', types: ['equity'] }
}

type Group = keyof typeof groups
type SortKey = 'code' | 'amount'

function JournalLines({
  companyId,
  filters,
  version,
  fundId,
  account,
  scope,
  onReportError
}: Pick<Props, 'companyId' | 'filters' | 'version' | 'onReportError'> & {
  fundId: string
  account: FundAccount
  scope: Scope
}) {
  const [page, setPage] = useState(1)
  const heading = useRef<HTMLHeadingElement>(null)
  const canOpenJournal = useCurrentTenantAccess().can(APP_ABILITIES.journalRead)

  const lines = useQuery({
    queryKey: ['fund-overview-lines', companyId, filters, version, fundId, account.id, scope, page],
    queryFn: ({ signal }) =>
      fetchLines(companyId, filters, version, fundId, account.id, scope, page, signal).catch(error => {
        if (!signal.aborted) onReportError(error)
        throw error
      }),
    gcTime: 0,
    retry: false
  })

  const rejection = reportRejection(lines.error)
  const denied = rejection === 'denied'

  useEffect(() => {
    heading.current?.focus()
  }, [page])

  return (
    <Stack spacing={2}>
      <Typography ref={heading} tabIndex={-1} component='h3' variant='h6'>
        Journal lines · {account.code} · {account.name} · {scopes[scope]} · Page {page}
      </Typography>
      {lines.isPaused ? (
        <Alert severity='warning'>Waiting for a connection.</Alert>
      ) : lines.isError ? (
        <Alert
          severity='error'
          action={
            !rejection && (
              <Button color='inherit' onClick={() => void lines.refetch()}>
                Retry
              </Button>
            )
          }
        >
          {rejection === 'changed'
            ? 'The report has changed. Generate it again to view journal lines.'
            : denied
              ? 'You do not have access to these journal lines.'
              : 'Unable to load journal lines.'}
        </Alert>
      ) : lines.isPending || lines.isFetching ? (
        <LinearProgress aria-label='Loading journal lines' />
      ) : !lines.data.data.length ? (
        <Typography role='status'>No posted lines for this account in the selected scope.</Typography>
      ) : (
        <Paper variant='outlined'>
          <TableContainer role='region' tabIndex={0} aria-label='Posted journal lines' sx={{ maxHeight: 420 }}>
            <Table size='small' stickyHeader aria-label={`${scopes[scope]} journal lines for ${account.name}`}>
              <TableHead>
                <TableRow>
                  <TableCell>Date</TableCell>
                  <TableCell>Journal</TableCell>
                  <TableCell align='right'>Debit</TableCell>
                  <TableCell align='right'>Credit</TableCell>
                </TableRow>
              </TableHead>
              <TableBody>
                {lines.data.data.map(line => (
                  <TableRow key={line.lineId} hover>
                    <TableCell sx={{ whiteSpace: 'nowrap' }}>{line.date}</TableCell>
                    <TableCell>
                      {canOpenJournal ? (
                        <Button
                          href={`/accounting/transactions/journal-entries/${line.entryId}`}
                          target='_blank'
                          rel='noopener noreferrer'
                          aria-label={`Open journal ${line.journalNumber} in a new tab`}
                          sx={{ color: 'var(--primary-action-color)', textDecoration: 'underline' }}
                        >
                          {line.journalNumber}
                        </Button>
                      ) : line.journalNumber}
                    </TableCell>
                    <TableCell align='right'>{money(line.debit)}</TableCell>
                    <TableCell align='right'>{money(line.credit)}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </TableContainer>
          <Stack direction='row' alignItems='center' justifyContent='space-between' flexWrap='wrap' gap={2} p={2}>
            <Typography variant='body2'>
              {(page - 1) * 20 + 1}–{Math.min(page * 20, lines.data.total)} of {lines.data.total}
            </Typography>
            <Pagination
              aria-label='Journal line pages'
              count={Math.ceil(lines.data.total / 20)}
              page={page}
              siblingCount={0}
              onChange={(_, next) => setPage(next)}
            />
          </Stack>
        </Paper>
      )}
    </Stack>
  )
}

export default function FundDetail({ fund, currency, field, companyId, filters, version, onClose, onReportError }: Props) {
  const titleId = useId()
  const fullScreen = useMediaQuery('(max-width: 1199px), (pointer: coarse) and (max-width: 1366px)')
  const heading = useRef<HTMLHeadingElement>(null)
  const [scope, setScope] = useState<Scope>(field === 'opening' || field === 'closing' ? field : 'period')

  const [group, setGroup] = useState<Group>(
    field === 'operating' ? 'operating' : field === 'other' ? 'equity' : 'position'
  )

  const [search, setSearch] = useState('')
  const [selected, setSelected] = useState<string>()
  const [sort, setSort] = useState<SortKey>('code')
  const [ascending, setAscending] = useState(true)

  const descriptions = {
    opening: `Posted before ${filters.date_from}.`,
    period: `${filters.date_from} to ${filters.date_to}, inclusive. Income, expenses and equity exclude closing journals.`,
    closing: `Posted through ${filters.date_to}, including closing journals.`
  }

  const types: string[] = groups[group].types
  const term = search.trim().toLowerCase()

  const accounts = fund.accounts
    .filter(account => !types.length || types.includes(account.type))
    .filter(account => `${account.code} ${account.name}`.toLowerCase().includes(term))
    .sort((a, b) => {
      const order = sort === 'amount' ? new Decimal(a[scope]).cmp(b[scope]) : codes.compare(a.code, b.code)

      return ascending ? order : -order
    })

  const account = accounts.find(row => row.id === selected)

  const amount = (label: string, value: string, nextScope: Scope, nextGroup: Group) => (
    <Button
      fullWidth
      sx={{ justifyContent: 'space-between', flexWrap: 'wrap', gap: 1, textAlign: 'start' }}
      onClick={() => {
        setScope(nextScope)
        setGroup(nextGroup)
        setSelected(undefined)
        setSearch('')
        heading.current?.focus()
      }}
    >
      <Typography component='span' variant='body2' color='text.primary'>
        {label}
      </Typography>
      <span>{money(value)}</span>
    </Button>
  )

  const column = (key: SortKey, label: string) => {
    const direction = ascending ? 'asc' : 'desc'

    return (
      <TableCell align={key === 'amount' ? 'right' : 'left'} sortDirection={sort === key && direction}>
        <TableSortLabel
          active={sort === key}
          direction={sort === key ? direction : 'asc'}
          onClick={() => {
            setAscending(sort !== key || !ascending)
            setSort(key)
          }}
        >
          {label}
        </TableSortLabel>
      </TableCell>
    )
  }

  return (
    <Dialog
      open
      fullWidth
      maxWidth='md'
      fullScreen={fullScreen}
      onClose={onClose}
      aria-labelledby={titleId}
      sx={{
        '& .MuiDialog-paper': { fontVariantNumeric: 'tabular-nums', overflowWrap: 'anywhere' },
        '& .MuiButtonBase-root, & .MuiInputBase-root': { minHeight: 44, minWidth: 44 },
        '& .MuiButton-textPrimary, & .MuiToggleButton-root.Mui-selected': { color: 'var(--primary-action-color)' },
        '& .MuiToggleButton-root.Mui-selected': { fontWeight: 700, boxShadow: 'inset 0 -3px currentColor' },
        '& .MuiTableCell-alignRight': { whiteSpace: 'nowrap' },
        '& .MuiTableCell-root a': { display: 'inline-flex', minWidth: 44, minHeight: 44, alignItems: 'center' },
        '& .Mui-focusVisible, & :focus-visible:not(input), & .MuiInputBase-root:focus-within': {
          outline: '2px solid currentColor',
          outlineOffset: -2
        }
      }}
    >
      <Stack direction='row' alignItems='center' justifyContent='space-between' sx={{ px: 4, py: 3 }}>
        <Box>
          <DialogTitle id={titleId} sx={{ p: 0 }}>
            {fund.name}
          </DialogTitle>
          <Typography variant='body2' color='text.secondary'>
            {fund.status} · {filters.date_from} to {filters.date_to} · {currency}
          </Typography>
        </Box>
        <Button onClick={onClose}>Close</Button>
      </Stack>
      <DialogContent dividers sx={{ p: { xs: 3, sm: 5 } }}>
        <Stack spacing={4}>
          {!!fund.issues.length && (
            <Alert severity='warning'>
              <Typography variant='subtitle2'>Review this fund</Typography>
              {fund.issues.map(issue => (
                <Typography key={issue} variant='body2'>
                  {issue}
                </Typography>
              ))}
            </Alert>
          )}
          <Box>
            <Typography variant='body2' sx={{ mb: 2 }}>
              Select an amount to see the posted accounts behind it. A fund’s position is not a spending limit.
            </Typography>
            <Paper
              variant='outlined'
              sx={{ display: 'grid', gridTemplateColumns: { sm: 'repeat(3, minmax(0, 1fr))' } }}
            >
              {amount(
                fund.opening.startsWith('-') ? 'Opening deficit' : 'Opening position',
                fund.opening,
                'opening',
                'position'
              )}
              {amount('Change this period', fund.change, 'period', 'position')}
              {amount(
                fund.closing.startsWith('-') ? 'Closing deficit' : 'Closing position',
                fund.closing,
                'closing',
                'position'
              )}
            </Paper>
          </Box>
          <Box sx={{ display: 'grid', gridTemplateColumns: { sm: 'repeat(2, minmax(0, 1fr))' }, gap: 4 }}>
            <Box>
              <Typography component='h3' variant='h6'>
                Closing position
              </Typography>
              {amount('Assets', fund.assets, 'closing', 'asset')}
              {amount('Less liabilities', fund.liabilities, 'closing', 'liability')}
              {amount('Reconciliation difference', fund.difference, 'closing', 'all')}
              <Typography variant='body2' color='text.secondary'>
                Difference compares closing position with equity plus unclosed earnings.
              </Typography>
            </Box>
            <Box>
              <Typography component='h3' variant='h6'>
                Period change
              </Typography>
              {amount('Income', fund.income, 'period', 'revenue')}
              {amount('Less expenses', fund.expenses, 'period', 'expense')}
              {amount(
                fund.operating.startsWith('-') ? 'Operating deficit' : 'Operating result',
                fund.operating,
                'period',
                'operating'
              )}
              {amount('Other equity changes', fund.other, 'period', 'equity')}
              <Typography variant='body2' color='text.secondary'>
                Other equity changes may include transfers. Transfers are not separately classified.
              </Typography>
            </Box>
          </Box>
          <Stack spacing={2}>
            <Typography ref={heading} tabIndex={-1} component='h3' variant='h6'>
              Accounts · {groups[group].label} · {scopes[scope]}
            </Typography>
            <ToggleButtonGroup
              exclusive
              fullWidth
              color='primary'
              aria-label='Journal date scope'
              value={scope}
              onChange={(_, next: Scope | null) => {
                if (!next) return
                setScope(next)
              }}
            >
              {Object.entries(scopes).map(([value, label]) => (
                <ToggleButton key={value} value={value}>
                  {label}
                </ToggleButton>
              ))}
            </ToggleButtonGroup>
            <Typography variant='body2' aria-live='polite'>
              {descriptions[scope]}
            </Typography>
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} sx={{ pt: 1 }}>
              <TextField
                select
                fullWidth
                size='small'
                label='Account group'
                value={group}
                slotProps={{ select: { native: true }, inputLabel: { shrink: true } }}
                onChange={event => {
                  setGroup(event.target.value as Group)
                  setSelected(undefined)
                }}
              >
                {Object.entries(groups).map(([key, item]) => (
                  <option key={key} value={key}>
                    {item.label}
                  </option>
                ))}
              </TextField>
              <TextField
                fullWidth
                size='small'
                type='search'
                label='Search account code or name'
                value={search}
                onChange={event => {
                  setSearch(event.target.value)
                  setSelected(undefined)
                }}
              />
            </Stack>
            <Typography variant='body2' color='text.secondary' role='status'>
              {accounts.length
                ? 'Select an account to view posted journal lines.'
                : 'No accounts match this selection.'}
            </Typography>
            {!!accounts.length && (
              <TableContainer component={Paper} role='region' tabIndex={0} aria-label='Fund accounts' variant='outlined' sx={{ maxHeight: 320 }}>
                <Table stickyHeader size='small' aria-label={`${scopes[scope]} accounts`}>
                  <TableHead>
                    <TableRow>
                      {column('code', 'Account')}
                      {column('amount', `${scopes[scope]} amount`)}
                    </TableRow>
                  </TableHead>
                  <TableBody>
                    {accounts.map(row => (
                      <TableRow key={row.id} hover selected={row.id === selected}>
                        <TableCell>
                          <Button
                            aria-pressed={row.id === selected}
                            sx={{ textAlign: 'start' }}
                            onClick={() => setSelected(row.id === selected ? undefined : row.id)}
                          >
                            {row.code} · {row.name} ({row.type})
                          </Button>
                        </TableCell>
                        <TableCell align='right'>{money(row[scope])}</TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              </TableContainer>
            )}
          </Stack>
          {account && (
            <JournalLines
              key={`${companyId}:${version}:${fund.id}:${account.id}:${scope}`}
              fundId={fund.id}
              account={account}
              companyId={companyId}
              version={version}
              filters={filters}
              scope={scope}
              onReportError={onReportError}
            />
          )}
          <Box>
            <Button href='/accounting/setup/fund-sources' target='_blank' rel='noopener noreferrer'>
              Open Setup → Fund Sources (new tab)
            </Button>
            <Typography variant='body2' color='text.secondary'>
              Select this fund’s activity and enter both dates to export all period activity as CSV.
            </Typography>
          </Box>
        </Stack>
      </DialogContent>
    </Dialog>
  )
}
