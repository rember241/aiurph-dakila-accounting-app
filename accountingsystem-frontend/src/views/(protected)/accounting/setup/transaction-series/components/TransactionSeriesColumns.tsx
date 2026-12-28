import type { GridColDef } from '@mui/x-data-grid'

import { Chip } from '@mui/material'

import { RegisterButton } from '@components/app/ServerRegister'
import type { JournalNumberColumn } from '@/features/(protected)/accounting/setup/transaction-series/model/transaction-series.types'

/**
 * Column factory for the transaction-series register.
 */
function getTransactionSeriesColumns(actions: {
  onEdit?: (row: JournalNumberColumn) => void
  onDelete?: (row: JournalNumberColumn) => void
}): GridColDef<JournalNumberColumn>[] {
  const columns: GridColDef<JournalNumberColumn>[] = [
    {
      field: 'name',
      headerName: 'TRANSACTION NAME',
      minWidth: 178,
      type: 'string',
      flex: 2,
      sortable: true,
      filterable: false
    },
    {
      field: 'prefix',
      headerName: 'PREFIX',
      minWidth: 100,
      type: 'string',
      flex: 1,
      sortable: false,
      filterable: false,
      valueFormatter: (value: string) => {
        return `${value}-`
      }
    },
    {
      field: 'startingNumber',
      headerName: 'NEXT NUMBER',
      type: 'number',
      flex: 1,
      minWidth: 140,
      align: 'right',
      headerAlign: 'right',
      sortable: false,
      filterable: false,
      valueFormatter: (value: number) => {
        const parsedNumber = String(value)

        // Add leading zeroes when presenting in the table
        return parsedNumber.padStart(4, '0')
      }
    },
    {
      field: 'preview',
      headerName: 'PREVIEW',
      minWidth: 128,
      type: 'string',
      flex: 1,
      sortable: false,
      filterable: false,
      renderCell: params => {
        const row = params.row as JournalNumberColumn

        return `${row.prefix}-${String(row.startingNumber).padStart(4, '0')}`
      }
    },
    {
      field: 'status',
      headerName: 'STATUS',
      minWidth: 120,
      type: 'string',
      flex: 1,
      align: 'center',
      headerAlign: 'center',
      sortable: false,
      filterable: false,
      renderCell: params => {
        const row = params.row as JournalNumberColumn
        const status = row.status.toUpperCase()

        return status === 'ACTIVE' ? (
          <Chip color='success' label={status} variant={'tonal'} />
        ) : (
          <Chip color='error' label={status} variant={'tonal'} />
        )
      }
    },
    {
      field: 'resetInterval',
      headerName: 'SAVED INTERVAL',
      minWidth: 158,
      description: 'For reference only. Automatic resets are inactive.',
      type: 'string',
      flex: 1,
      sortable: false,
      filterable: false,
      valueFormatter: (value: string) => {
        // Capitalize first letter of the word
        return `${value.charAt(0).toUpperCase()}${value.slice(1)}`
      }
    }
  ]

  if (actions.onEdit || actions.onDelete) {
    columns.push({
      field: 'actions',
      headerName: 'ACTIONS',
      type: 'actions',
      width: actions.onEdit && actions.onDelete ? 124 : 96,
      sortable: false,
      filterable: false,
      getActions: ({ row }) => {
        const items = []

        if (actions.onEdit) {
          items.push(
            <RegisterButton
              key='edit'
              label={`Edit series ${row.name}`}
              icon='pencil'
              onClick={() => actions.onEdit?.(row)}
            />
          )
        }

        if (actions.onDelete && !row.isUsed) {
          items.push(
            <RegisterButton
              key='delete'
              label={`Delete series ${row.name}`}
              icon='trash'
              color='error'
              onClick={() => actions.onDelete?.(row)}
            />
          )
        }

        return items
      }
    })
  }

  return columns
}

export default getTransactionSeriesColumns
