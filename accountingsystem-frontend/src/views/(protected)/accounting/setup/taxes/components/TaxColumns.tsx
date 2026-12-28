import type { GridColDef } from '@mui/x-data-grid'

import { Chip, IconButton, Tooltip } from '@mui/material'

import type { TaxColumn } from '@/features/(protected)/accounting/setup/taxes/model/taxes.types'

function getTaxColumns({
  onEdit,
  onDelete
}: {
  onEdit?: (row: TaxColumn) => void
  onDelete?: (row: TaxColumn) => void
}): GridColDef<TaxColumn>[] {
  const columns: GridColDef<TaxColumn>[] = [
    {
      field: 'name',
      headerName: 'NAME',
      minWidth: 156,
      type: 'string',
      flex: 2,
      sortable: true,
      filterable: false
    },
    {
      field: 'rate',
      headerName: 'RATE',
      minWidth: 96,
      align: 'right',
      headerAlign: 'right',
      type: 'number',
      flex: 1,
      sortable: true,
      filterable: false,
      valueFormatter: (value: number) => {
        return `${value}%`
      }
    },
    {
      field: 'journalInputVat',
      headerName: 'PURPOSE',
      flex: 1,
      minWidth: 160,
      sortable: false,
      filterable: false,
      valueFormatter: value => (value === true ? 'Journal input VAT' : 'Other tax')
    },
    {
      field: 'status',
      headerName: 'STATUS',
      minWidth: 120,
      type: 'string',
      flex: 1,
      headerAlign: 'center',
      align: 'center',
      sortable: false,
      filterable: false,
      renderCell: params => {
        const row = params.row as TaxColumn
        const status = row.status.toUpperCase()

        return status === 'ACTIVE' ? (
          <Chip color='success' label={status} variant={'tonal'} />
        ) : (
          <Chip color='error' label={status} variant={'tonal'} />
        )
      }
    }
  ]

  if (onEdit || onDelete) {
    columns.push({
      field: 'actions',
      headerName: 'ACTIONS',
      headerAlign: 'center',
      align: 'center',
      disableColumnMenu: true,
      disableExport: true,
      width: onEdit && onDelete ? 110 : 90,
      sortable: false,
      filterable: false,
      renderCell: ({ row }) => (
        <>
          {onEdit && (
            <Tooltip title='Edit tax'>
              <IconButton size='small' aria-label={`Edit ${row.name}`} onClick={() => onEdit(row)}>
                <i className='bx bx-pencil' />
              </IconButton>
            </Tooltip>
          )}
          {onDelete && (
            <Tooltip title='Delete tax'>
              <IconButton size='small' aria-label={`Delete ${row.name}`} onClick={() => onDelete(row)}>
                <i className='bx bx-trash' />
              </IconButton>
            </Tooltip>
          )}
        </>
      )
    })
  }

  return columns
}

export default getTaxColumns
