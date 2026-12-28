import { Chip, Stack } from '@mui/material'
import { GridActionsCell, type GridColDef } from '@mui/x-data-grid'

import { RegisterButton } from '@components/app/ServerRegister'
import type { FiscalYear } from '@/features/(protected)/accounting/setup/period-management/models/period-management.types'
import { canSetCurrent, yearProgress } from '@/features/(protected)/accounting/setup/period-management/utils/closure'

type Actions = {
  edit?: (year: FiscalYear) => void
  current?: (year: FiscalYear) => void
  remove?: (year: FiscalYear) => void
}

export default function getFiscalYearsTableColumns({ edit, current, remove }: Actions): GridColDef<FiscalYear>[] {
  const columns: GridColDef<FiscalYear>[] = [
    { field: 'code', headerName: 'Code', width: 115 },
    { field: 'name', headerName: 'Fiscal year', flex: 1, minWidth: 180 },
    {
      field: 'status',
      headerName: 'Status',
      width: 185,
      renderCell: ({ row }) => (
        <Stack direction='row' gap={1} alignItems='center'>
          <Chip
            size='small'
            variant='tonal'
            color={row.status === 'open' ? 'success' : 'secondary'}
            label={row.status === 'open' ? 'Open' : 'Closed'}
          />
          {row.is_current && <Chip size='small' color='primary' label='Current' />}
        </Stack>
      )
    },
    {
      field: 'start_date',
      headerName: 'Start date',
      width: 130,
      valueFormatter: (value: string) => value.slice(0, 10)
    },
    { field: 'end_date', headerName: 'End date', width: 130, valueFormatter: (value: string) => value.slice(0, 10) },
    {
      field: 'closed_periods_count',
      headerName: 'Final closes',
      width: 125,
      align: 'right',
      headerAlign: 'right',
      renderCell: ({ row }) => (yearProgress(row) ? `${row.closed_periods_count}/${row.periods_count}` : 'Unavailable')
    }
  ]

  if (edit || remove)
    columns.push({
      field: 'actions',
      headerName: 'Actions',
      width: 142,
      type: 'actions',
      renderCell: params => (
        <GridActionsCell {...params} suppressChildrenValidation>
          {edit && (
            <RegisterButton
              label={`Settings for ${params.row.code}`}
              icon='cog'
              onClick={() => edit(params.row)}
            />
          )}
          {current && canSetCurrent(params.row) && (
            <RegisterButton
              label={`Set ${params.row.code} current`}
              icon='check-circle'
              onClick={() => current(params.row)}
            />
          )}
          {remove && (
            <RegisterButton
              label={`Delete ${params.row.code}`}
              icon='trash'
              color='error'
              onClick={() => remove(params.row)}
            />
          )}
        </GridActionsCell>
      )
    })

  return columns.map(column => ({ ...column, sortable: false, filterable: false }))
}
