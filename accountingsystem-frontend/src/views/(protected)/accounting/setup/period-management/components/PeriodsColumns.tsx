import { Chip, IconButton, Tooltip } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'

import type { AccountingPeriod } from '@/features/(protected)/accounting/setup/period-management/models/period-management.types'

export default function getPeriodsTableColumns(
  edit?: (period: AccountingPeriod) => void
): GridColDef<AccountingPeriod>[] {
  const columns: GridColDef<AccountingPeriod>[] = [
    { field: 'period_number', headerName: 'No.', width: 70, align: 'right', headerAlign: 'right' },
    { field: 'name', headerName: 'Period', minWidth: 160, flex: 1 },
    {
      field: 'start_date',
      headerName: 'Start date',
      minWidth: 130,
      flex: 1,
      valueFormatter: (value: string) => value.slice(0, 10)
    },
    {
      field: 'end_date',
      headerName: 'End date',
      minWidth: 130,
      flex: 1,
      valueFormatter: (value: string) => value.slice(0, 10)
    },
    {
      field: 'status',
      headerName: 'Status',
      width: 160,
      renderCell: ({ row }) => (
        <Chip
          size='small'
          variant='tonal'
          color={row.status === 'closed' ? 'error' : row.status === 'open' ? 'success' : 'warning'}
          label={row.status === 'closed' ? 'Final closed' : row.status === 'open' ? 'Open' : 'Soft closed'}
        />
      )
    }
  ]

  if (edit)
    columns.push({
      field: 'actions',
      headerName: 'Actions',
      width: 100,
      renderCell: ({ row, hasFocus }) => (
        <Tooltip title='Period settings'>
          <IconButton aria-label={`Settings for ${row.name}`} tabIndex={hasFocus ? 0 : -1} onClick={() => edit(row)}>
            <i className='bx-cog' />
          </IconButton>
        </Tooltip>
      )
    })

  return columns.map(column => ({ ...column, sortable: false, filterable: false }))
}
