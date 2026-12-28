import { useState, type ReactNode } from 'react'

import {
  Alert,
  Button,
  IconButton,
  type IconButtonProps,
  MenuItem,
  Pagination,
  Paper,
  Stack,
  TextField,
  Tooltip,
  Typography,
  useMediaQuery
} from '@mui/material'
import { GridActionsCell, type GridColDef } from '@mui/x-data-grid'

import CustomTable from '@components/app/CustomTable'
import { changeOrder, initialOrder, type RegisterOrder } from './register-order'

export type RegisterColumn<Row, Field extends string> = {
  label: string
  sort?: Field
  width?: number
  numeric?: boolean
  render: (row: Row, tabIndex?: 0 | -1) => ReactNode
}

export type RegisterAction = {
  label: string
  icon: string
  color?: IconButtonProps['color']
  disabled?: boolean
  onClick: () => void
}

// GridActionsCell passes its roving tab index and key handlers into each child.
export function RegisterButton({ label, icon, ...props }: IconButtonProps & RegisterAction) {
  return (
    <Tooltip title={label} disableInteractive={props['aria-disabled'] === true}>
      <IconButton size='small' role='menuitem' aria-label={label} {...props}>
        <i className={`bx bx-${icon}`} aria-hidden='true' />
      </IconButton>
    </Tooltip>
  )
}

export function useRegisterOrder<Field extends string>(field: Field) {
  const [order, setOrder] = useState(() => initialOrder(field))

  return {
    order,
    change: (update: Partial<RegisterOrder<Field>>) => setOrder(current => changeOrder(current, update))
  }
}

type Props<Row, Field extends string> = {
  title: string
  data?: { items: Row[]; total: number }
  failed: boolean
  retry: () => void
  busy?: boolean
  empty: ReactNode
  columns: RegisterColumn<Row, Field>[]
  actions?: (row: Row) => RegisterAction[]
  actionWidth?: number
  order: RegisterOrder<Field>
  change: (update: Partial<RegisterOrder<Field>>) => void
}

export default function ServerRegister<Row extends { id: string }, Field extends string>({
  title,
  data,
  failed,
  retry,
  busy,
  empty,
  columns,
  actions,
  actionWidth = 132,
  order,
  change
}: Props<Row, Field>) {
  const compact = useMediaQuery('(max-width: 1279px)')
  const { page, perPage, sortField, sortDir } = order
  const sortable = columns.filter(column => column.sort)

  function sort(field: string, direction: 'asc' | 'desc') {
    const key = sortable.find(column => column.sort === field)?.sort

    if (key) change({ sortField: key, sortDir: direction })
  }

  function buttons(row: Row) {
    return actions?.(row).map(action => (
      <RegisterButton key={action.label} role={compact ? undefined : 'menuitem'} {...action} />
    ))
  }

  const grid: GridColDef<Row>[] = columns.map(column => ({
    field: column.sort ?? column.label,
    headerName: column.label,
    width: column.width,
    minWidth: column.width ?? 150,
    flex: column.width ? undefined : 1,
    align: column.numeric ? 'right' : 'left',
    headerAlign: column.numeric ? 'right' : 'left',
    sortable: !!column.sort,
    sortingOrder: ['asc', 'desc'],
    filterable: false,
    disableColumnMenu: true,
    renderCell: ({ row, tabIndex }) => column.render(row, tabIndex)
  }))

  if (actions) {
    grid.push({
      field: 'actions',
      headerName: 'Actions',
      type: 'actions',
      width: actionWidth,
      sortable: false,
      filterable: false,
      disableColumnMenu: true,
      renderCell: props => (
        <GridActionsCell {...props} suppressChildrenValidation>
          {buttons(props.row)}
        </GridActionsCell>
      )
    })
  }

  if (failed) {
    return (
      <Alert
        severity='error'
        action={
          <Button color='inherit' onClick={retry}>
            Retry
          </Button>
        }
      >
        Could not load {title}.
      </Alert>
    )
  }

  if (data && !data.items.length) {
    return page === 1 ? (
      empty
    ) : (
      <Alert severity='info' action={<Button onClick={() => change({ page: 1 })}>First page</Button>}>
        No rows remain on this page.
      </Alert>
    )
  }

  return (
    <Paper component='section' aria-label={title} sx={{ minWidth: 0, overflow: 'hidden' }}>
      {compact ? (
        <>
          <Stack direction='row' spacing={2} sx={{ p: 3 }}>
            <TextField
              select
              label='Sort by'
              fullWidth
              size='small'
              value={sortField}
              onChange={event => sort(event.target.value, sortDir)}
            >
              {sortable.map(column => (
                <MenuItem key={column.sort} value={column.sort}>
                  {column.label}
                </MenuItem>
              ))}
            </TextField>
            <Button variant='outlined' onClick={() => sort(sortField, sortDir === 'asc' ? 'desc' : 'asc')}>
              {sortDir === 'asc' ? 'Ascending' : 'Descending'}
            </Button>
          </Stack>
          {!data && (
            <Typography role='status' sx={{ p: 3 }}>
              Loading {title}…
            </Typography>
          )}
          {data?.items.map(row => (
            <Stack component='article' spacing={1.5} key={row.id} sx={{ p: 4, borderTop: 1, borderColor: 'divider' }}>
              {columns.map(column => (
                <Stack key={column.label} direction='row' alignItems='center' spacing={2}>
                  <Typography variant='caption' color='text.secondary' sx={{ width: '32%' }}>
                    {column.label}
                  </Typography>
                  <Stack
                    sx={{
                      flex: 1,
                      minWidth: 0,
                      overflowWrap: 'anywhere',
                      alignItems: column.numeric ? 'end' : 'start'
                    }}
                  >
                    {column.render(row, 0)}
                  </Stack>
                </Stack>
              ))}
              {actions && (
                <Stack direction='row' justifyContent='end' spacing={1}>
                  {buttons(row)}
                </Stack>
              )}
            </Stack>
          ))}
        </>
      ) : (
        <CustomTable
          aria-label={title}
          rows={data?.items ?? []}
          columns={grid}
          disableRowSelectionOnClick
          loading={!data || busy}
          getRowHeight={() => 'auto'}
          paginationMode='server'
          sortingMode='server'
          filterMode='server'
          rowCount={data?.total ?? -1}
          paginationModel={{ page: page - 1, pageSize: perPage }}
          sortModel={[{ field: sortField, sort: sortDir }]}
          onSortModelChange={model => {
            const item = model[0]

            if (item?.sort) sort(item.field, item.sort)
          }}
          slots={{ footer: () => null }}
          sx={{
            p: 2,
            '& .MuiDataGrid-columnHeaderTitle': { fontWeight: 700 },
            '& .MuiDataGrid-cell': {
              display: 'flex',
              alignItems: 'center',
              whiteSpace: 'normal',
              overflowWrap: 'anywhere',
              py: 2
            },
            '& .MuiDataGrid-cell--textRight': {
              justifyContent: 'flex-end',
              textAlign: 'right',
              fontVariantNumeric: 'tabular-nums'
            }
          }}
        />
      )}
      <Stack
        direction={{ xs: 'column', sm: 'row' }}
        alignItems='center'
        justifyContent='space-between'
        spacing={2}
        sx={{ p: 3 }}
      >
        <Stack direction='row' alignItems='center' spacing={2}>
          <TextField
            select
            label='Rows per page'
            size='small'
            value={perPage}
            sx={{ width: 130 }}
            onChange={event => change({ perPage: Number(event.target.value) })}
          >
            {[5, 10, 20, 30, 50].map(size => (
              <MenuItem key={size} value={size}>
                {size}
              </MenuItem>
            ))}
          </TextField>
          <Typography role='status' variant='body2'>
            {data
              ? `${(page - 1) * perPage + 1}–${(page - 1) * perPage + data.items.length} of ${data.total}`
              : 'Loading…'}
          </Typography>
        </Stack>
        <Pagination
          aria-label={`${title} pages`}
          size={compact ? 'small' : 'medium'}
          siblingCount={compact ? 0 : 1}
          page={page}
          count={data ? Math.ceil(data.total / perPage) : page}
          onChange={(_, next) => change({ page: next })}
        />
      </Stack>
    </Paper>
  )
}
