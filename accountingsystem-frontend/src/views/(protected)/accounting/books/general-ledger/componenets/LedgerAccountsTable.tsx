import { useMemo, useState } from 'react'

import {
  Box,
  Chip,
  Collapse,
  Dialog,
  DialogContent,
  DialogTitle,
  IconButton,
  LinearProgress,
  Pagination,
  Paper,
  Stack,
  Table,
  TableBody,
  TableCell,
  TableContainer,
  TableHead,
  TablePagination,
  TableRow,
  TableSortLabel,
  Tooltip,
  Typography,
  useMediaQuery
} from '@mui/material'
import type { Theme } from '@mui/material/styles'
import type { TablePaginationActionsProps } from '@mui/material/TablePaginationActions'

import type { GeneralLedgerAccount } from '@/features/(protected)/accounting/books/general-ledger/model/general-ledger.types'
import { formatReportMoney, ReportDecimal } from '@/features/(protected)/accounting/reports/report-money'

import LedgerAccountActivity, { type LedgerActivityView } from './LedgerAccountActivity'

function LedgerPages({ count, rowsPerPage, page, onPageChange }: TablePaginationActionsProps) {
  return (
    <Pagination
      aria-label='Ledger account pages'
      count={Math.ceil(count / rowsPerPage)}
      page={page + 1}
      size='small'
      siblingCount={0}
      onChange={(_, next) => onPageChange(null, next - 1)}
    />
  )
}

const columns = [
  { key: 'code', label: 'Account code' },
  { key: 'name', label: 'Account name' },
  { key: 'type', label: 'Account type' },
  { key: 'openingBalance', label: 'Posted opening balance' },
  { key: 'debit', label: 'Debit' },
  { key: 'credit', label: 'Credit' },
  { key: 'balance', label: 'Ending balance' }
] as const

type LedgerSortField = (typeof columns)[number]['key']

function LedgerAccountRow({
  account,
  stale,
  periodLabel,
  fullScreenDialog
}: {
  account: GeneralLedgerAccount
  stale: boolean
  periodLabel: string
  fullScreenDialog: boolean
}) {
  const [expanded, setExpanded] = useState(false)
  const [dialogOpen, setDialogOpen] = useState(false)
  const [view, setView] = useState<LedgerActivityView>('transactions')
  const detailsId = `ledger-activity-${account.id}`
  const dialogTitleId = `${detailsId}-dialog-title`
  const dialogPeriodId = `${detailsId}-dialog-period`

  return (
    <>
      <TableRow hover selected={expanded}>
        <TableCell padding='checkbox'>
          <Stack direction='row' alignItems='center' gap={0.5} sx={{ px: 1.5 }}>
            <IconButton
              size='small'
              aria-label={`${expanded ? 'Hide' : 'Show'} transactions for ${account.name}`}
              aria-expanded={expanded}
              aria-controls={expanded ? detailsId : undefined}
              onClick={() => setExpanded(value => !value)}
            >
              <i className={expanded ? 'bx-chevron-up' : 'bx-chevron-down'} aria-hidden='true' />
            </IconButton>
            <Tooltip title='Open in dialog'>
              <IconButton
                size='small'
                aria-label={`Open activity for ${account.name} in dialog`}
                disabled={stale}
                onClick={() => setDialogOpen(true)}
              >
                <i className='bx-expand-alt' aria-hidden='true' />
              </IconButton>
            </Tooltip>
          </Stack>
        </TableCell>
        <TableCell sx={{ whiteSpace: 'nowrap' }}>{account.code}</TableCell>
        <TableCell component='th' scope='row'>{account.name}</TableCell>
        <TableCell>
          <Chip size='small' variant='tonal' label={account.type} sx={{ textTransform: 'capitalize' }} />
        </TableCell>
        <TableCell align='right'>{formatReportMoney(account.openingBalance)}</TableCell>
        <TableCell align='right'>{formatReportMoney(account.debit)}</TableCell>
        <TableCell align='right'>{formatReportMoney(account.credit)}</TableCell>
        <TableCell align='right' sx={{ fontWeight: 700 }}>{formatReportMoney(account.balance)}</TableCell>
      </TableRow>
      <TableRow aria-hidden={!expanded}>
        <TableCell colSpan={columns.length + 1} sx={{ p: 0, borderBottom: expanded ? undefined : 0 }}>
          <Collapse in={expanded} unmountOnExit sx={{ bgcolor: 'action.hover' }}>
            <Box id={detailsId} sx={{ boxSizing: 'border-box', width: '100%', maxWidth: '100cqw', p: { xs: 2.5, sm: 4 } }}>
              <Typography variant='subtitle1' sx={{ mb: 2, fontWeight: 700 }}>{account.name} activity</Typography>
              <LedgerAccountActivity account={account} view={view} onViewChange={setView} onOpenDialog={() => setDialogOpen(true)} />
            </Box>
          </Collapse>
        </TableCell>
      </TableRow>
      <Dialog
        open={dialogOpen && !stale}
        onClose={() => setDialogOpen(false)}
        fullScreen={fullScreenDialog}
        fullWidth
        maxWidth='lg'
        aria-labelledby={dialogTitleId}
        aria-describedby={dialogPeriodId}
        slotProps={{ paper: { sx: { borderRadius: { xs: 0, sm: 3 } } } }}
      >
        <DialogTitle component='div' sx={{ px: { xs: 3, sm: 5 }, py: 3, borderBottom: 1, borderColor: 'divider' }}>
          <Stack direction='row' justifyContent='space-between' alignItems='flex-start' gap={2}>
            <Box>
              <Typography id={dialogTitleId} component='h2' variant='h5' fontWeight={700}>{account.name} activity</Typography>
              <Typography id={dialogPeriodId} variant='body2' color='text.secondary' sx={{ mt: 0.5 }}>
                {account.code} · {periodLabel}
              </Typography>
            </Box>
            <IconButton aria-label='Close account activity' onClick={() => setDialogOpen(false)} size='small'>
              <i className='bx-x' aria-hidden='true' />
            </IconButton>
          </Stack>
        </DialogTitle>
        <DialogContent sx={{ p: { xs: 3, sm: 5 }, '&:first-of-type': { pt: { xs: 3, sm: 5 } } }}>
          <LedgerAccountActivity account={account} view={view} onViewChange={setView} />
        </DialogContent>
      </Dialog>
    </>
  )
}

export default function LedgerAccountsTable({
  accounts,
  stale,
  loading,
  periodLabel
}: {
  accounts: GeneralLedgerAccount[]
  stale: boolean
  loading: boolean
  periodLabel: string
}) {
  const fullScreenDialog = useMediaQuery((theme: Theme) => theme.breakpoints.down('sm'))
  const [page, setPage] = useState(0)
  const [pageSize, setPageSize] = useState(10)

  const [sort, setSort] = useState<{ field: LedgerSortField; direction: 'asc' | 'desc' }>({
    field: 'name',
    direction: 'asc'
  })

  const sorted = useMemo(() => {
    return [...accounts].sort((left, right) => {
      const a = left[sort.field]
      const b = right[sort.field]

      const comparison = sort.field !== 'code' && sort.field !== 'name' && sort.field !== 'type'
        ? new ReportDecimal(a).cmp(b)
        : String(a).localeCompare(String(b), undefined, { numeric: true, sensitivity: 'base' })

      return sort.direction === 'asc' ? comparison : -comparison
    })
  }, [accounts, sort])

  const currentPage = Math.min(page, Math.max(0, Math.ceil(sorted.length / pageSize) - 1))

  return (
    <Paper variant='outlined' aria-busy={loading} sx={{ borderRadius: 2, overflow: 'hidden' }}>
      {loading && <LinearProgress aria-label='Loading ledger accounts' />}
      <TableContainer sx={{ containerType: 'inline-size' }}>
        <Table size='small' aria-label='General ledger accounts'>
          <TableHead sx={{ bgcolor: 'action.hover' }}>
            <TableRow>
              <TableCell padding='checkbox' aria-label='Account activity' />
              {columns.map(({ key, label }, index) => (
                <TableCell
                  key={key}
                  align={index < 3 ? 'left' : 'right'}
                  sortDirection={sort.field === key ? sort.direction : false}
                  sx={{ whiteSpace: 'nowrap' }}
                >
                  <TableSortLabel
                    active={sort.field === key}
                    direction={sort.field === key ? sort.direction : 'asc'}
                    onClick={() => {
                      setSort(previous => ({
                        field: key,
                        direction: previous.field === key && previous.direction === 'asc' ? 'desc' : 'asc'
                      }))
                      setPage(0)
                    }}
                  >
                    {label}
                  </TableSortLabel>
                </TableCell>
              ))}
            </TableRow>
          </TableHead>
          <TableBody>
            {sorted.slice(currentPage * pageSize, (currentPage + 1) * pageSize).map(account => (
              <LedgerAccountRow key={`${account.id}-${stale}`} stale={stale} account={account} periodLabel={periodLabel} fullScreenDialog={fullScreenDialog} />
            ))}
          </TableBody>
        </Table>
      </TableContainer>
      <TablePagination
        component='div'
        ActionsComponent={LedgerPages}
        sx={{ '& .MuiTablePagination-toolbar': { flexWrap: 'wrap', justifyContent: 'flex-end', gap: 1 } }}
        count={sorted.length}
        rowsPerPage={pageSize}
        rowsPerPageOptions={[10, 25, 50]}
        page={currentPage}
        onPageChange={(_, next) => setPage(next)}
        onRowsPerPageChange={event => {
          setPageSize(Number(event.target.value))
          setPage(0)
        }}
      />
    </Paper>
  )
}
