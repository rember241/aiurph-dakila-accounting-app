import { GridActionsCell, type GridColDef } from '@mui/x-data-grid'

import Box from '@mui/material/Box'

import Chip from '@mui/material/Chip'

import Tooltip from '@mui/material/Tooltip'

import { RegisterButton } from '@components/app/ServerRegister'
import type { AccountColumn } from '@/features/(protected)/accounting/setup/chart-of-accounts/model/accounts.types'

export function getAccountTableColumns(actions: {
  onView: (row: AccountColumn) => void
  onEdit: (row: AccountColumn) => void
  onDelete: (row: AccountColumn) => void
  canEditAccounts?: boolean
  canDeleteAccounts?: boolean
}): GridColDef<AccountColumn>[] {
  const canEditAccounts = actions.canEditAccounts ?? true
  const canDeleteAccounts = actions.canDeleteAccounts ?? true

  return [
    {
      field: 'code',
      headerName: 'CODE',
      width: 112
    },
    {
      field: 'name',
      headerName: 'NAME',
      minWidth: 245,
      flex: 1,
      renderCell: params => {
        const row = params.row

        const isSystem = row.is_system

        return (
          <Box display='inline-flex' alignItems='center' gap={2}>
            <Box display='flex' alignItems='center' gap={2}>
              <Tooltip
                color={'warning'}
                title={isSystem ? 'This account is a system account and cannot be modified' : ''}
              >
                <Chip
                  size='small'
                  color={isSystem ? 'secondary' : 'primary'}
                  icon={isSystem ? <i className='bx bx-lock' style={{ fontSize: 16 }} /> : <i className='bx bx-user' />}
                  label={isSystem ? 'System' : 'Custom'}
                  variant='tonal'
                />
              </Tooltip>
            </Box>
            {row.name}
          </Box>
        )
      }
    },
    {
      field: 'account_type_name',
      headerName: 'ACCOUNT TYPE',
      minWidth: 208,
      flex: 1,
      renderCell: params => {
        const row = params.row
        const isBalanceSheet = row.statement_group === 'balance_sheet'

        return (
          <Box display='inline-flex' alignItems='center' gap={2}>
            <Chip
              color={isBalanceSheet ? 'primary' : 'warning'}
              label={isBalanceSheet ? 'BAL' : 'INC'}
              variant='tonal'
            />
            {row.account_type_name}
          </Box>
        )
      }
    },
    {
      field: 'detail_type_name',
      headerName: 'DETAIL TYPE',
      minWidth: 170,
      flex: 1,
      renderCell: params => {
        const row = params.row

        return row.detail_type_name ?? '-'
      }
    },

    {
      field: 'actions',
      headerName: 'ACTIONS',
      type: 'actions',
      width: 144,
      renderCell: params => {
        const row = params.row

        return (
          <GridActionsCell {...params} suppressChildrenValidation>
            <RegisterButton icon='show' label={`View ${row.name}`} onClick={() => actions.onView(row)} />
            {!row.is_system && canEditAccounts && (
              <RegisterButton icon='pencil' label={`Edit ${row.name}`} onClick={() => actions.onEdit(row)} />
            )}
            {!row.is_system && canDeleteAccounts && (
              <RegisterButton icon='trash' color='error' label={`Delete ${row.name}`} onClick={() => actions.onDelete(row)} />
            )}
          </GridActionsCell>
        )
      }
    }
  ]
}

export default getAccountTableColumns
