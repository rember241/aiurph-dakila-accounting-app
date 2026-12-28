import type { GridColDef } from '@mui/x-data-grid'

import { Chip, Tooltip } from '@mui/material'

import { RegisterButton } from '@components/app/ServerRegister'
import type { FundSourceColumn } from '@/features/(protected)/accounting/setup/fund-sources/model/fund-sources.types'

function getFundSourceColumns(actions: {
  onEdit?: (row: FundSourceColumn) => void
  onDelete?: (row: FundSourceColumn) => void
  deleting?: boolean
  onDeactivate?: (row: FundSourceColumn) => void
  onViewActivity: (row: FundSourceColumn) => void
}): GridColDef<FundSourceColumn>[] {
  return [
    {
      field: 'name',
      headerName: 'NAME',
      type: 'string',
      flex: 2,
      minWidth: 180,
      sortable: true,
      filterable: false
    },
    {
      field: 'usageCount',
      headerName: 'USED IN',
      type: 'number',
      flex: 1,
      minWidth: 130,
      align: 'right',
      headerAlign: 'right',
      sortable: false,
      filterable: false,
      renderCell: params => {
        const count = params.row.usageCount

        return (
          <Tooltip
            title={
              count > 0
                ? `Referenced by ${count} journal ${count === 1 ? 'entry' : 'entries'}. Renaming keeps this link.`
                : 'Not referenced by any journal entry yet.'
            }
          >
            <Chip
              tabIndex={params.tabIndex}
              size='small'
              variant='tonal'
              color={count > 0 ? 'primary' : 'default'}
              label={count > 0 ? `${count} ${count === 1 ? 'entry' : 'entries'}` : 'Not used'}
            />
          </Tooltip>
        )
      }
    },
    {
      field: 'status',
      headerName: 'STATUS',
      type: 'string',
      flex: 1,
      minWidth: 120,
      headerAlign: 'center',
      align: 'center',
      sortable: false,
      filterable: false,
      renderCell: params => {
        const row = params.row as FundSourceColumn
        const status = row.status.toUpperCase()

        return status === 'ACTIVE' ? (
          <Chip color='success' label={status} variant={'tonal'} />
        ) : (
          <Chip color='error' label={status} variant={'tonal'} />
        )
      }
    },
    {
      field: 'actions',
      headerName: 'ACTIONS',
      type: 'actions',
      width: 144,
      sortable: false,
      filterable: false,
      getActions: params => {
        const row = params.row as FundSourceColumn

        const items = [
          <RegisterButton
            key={`activity(${row.id})`}
            icon='list-ul'
            label={`View activity for ${row.name}`}
            onClick={() => actions.onViewActivity(row)}
          />
        ]

        if (actions.onEdit) {
          items.push(
            <RegisterButton
              key={`edit(${row.id})`}
              icon='pencil'
              label={`Edit ${row.name}`}
              onClick={() => actions.onEdit?.(row)}
            />
          )
        }

        if (row.usageCount === 0 && actions.onDelete) {
          items.push(
            <RegisterButton
              key={`delete(${row.id})`}
              icon='trash'
              color='error'
              data-delete-fund={row.id}
              aria-disabled={actions.deleting}
              label={`Delete ${row.name}`}
              onClick={() => {
                if (!actions.deleting) actions.onDelete?.(row)
              }}
            />
          )
        } else if (row.usageCount > 0 && row.status === 'active' && actions.onDeactivate) {
          items.push(
            <RegisterButton
              key={`deactivate(${row.id})`}
              icon='pause-circle'
              label={`Set ${row.name} inactive`}
              onClick={() => actions.onDeactivate?.(row)}
            />
          )
        }

        return items
      }
    }
  ]
}

export default getFundSourceColumns
