'use client'

import React, { useEffect, useState } from 'react'

import { MenuItem, Pagination, Stack, TextField, Typography } from '@mui/material'
import {
  DataGrid,
  gridPaginationModelSelector,
  gridPaginationRowCountSelector,
  useGridApiContext,
  useGridSelector
} from '@mui/x-data-grid'

import type { GridColDef, GridRowIdGetter, GridValidRowModel, DataGridProps } from '@mui/x-data-grid'

import type { SxProps } from '@mui/system'

/**
 * Shared DataGrid wrapper used by most register-style ERP screens.
 *
 * Centralizing the defaults here keeps pagination, quick filtering, sizing,
 * and table spacing consistent across modules without every page rebuilding
 * the same DataGrid setup.
 */

type Props<T extends GridValidRowModel> = {
  'aria-label'?: string
  rows: T[]
  columns: GridColDef<T>[]
  loading?: boolean
  getRowId?: GridRowIdGetter<T>

  // UI toggles
  checkBoxSelection?: boolean
  showToolbar?: boolean
  disableColumnResize?: boolean
  sx?: SxProps

  // server mode support (optional)
  paginationMode?: DataGridProps<T>['paginationMode']
  sortingMode?: DataGridProps<T>['sortingMode']
  filterMode?: DataGridProps<T>['filterMode']

  rowCount?: number
  paginationModel?: DataGridProps<T>['paginationModel']
  onPaginationModelChange?: DataGridProps<T>['onPaginationModelChange']
  isRowSelectable?: DataGridProps<T>['isRowSelectable']
  getRowClassName?: DataGridProps<T>['getRowClassName']
  getRowHeight?: DataGridProps<T>['getRowHeight']
  rowSelectionModel?: DataGridProps<T>['rowSelectionModel']
  onRowSelectionModelChange?: DataGridProps<T>['onRowSelectionModelChange']
  disableRowSelectionOnClick?: DataGridProps<T>['disableRowSelectionOnClick']

  sortModel?: DataGridProps<T>['sortModel']
  onSortModelChange?: DataGridProps<T>['onSortModelChange']

  // advanced overrides (optional)
  slots?: Partial<DataGridProps<T>['slots']>
  slotProps?: DataGridProps<T>['slotProps']
}

const sizes = [5, 10, 20, 30, 50]

function ServerPages() {
  const api = useGridApiContext()
  const { page, pageSize } = useGridSelector(api, gridPaginationModelSelector)
  const total = useGridSelector(api, gridPaginationRowCountSelector)

  return (
    <Stack direction='row' alignItems='center' justifyContent='space-between' flexWrap='wrap' gap={3} py={3} width='100%'>
      <Stack direction='row' gap={3} alignItems='center' flexWrap='wrap'>
        <TextField
          label='Rows per page'
          size='small'
          select
          value={pageSize}
          sx={{ minWidth: 126 }}
          onChange={event => api.current.setPaginationModel({ page: 0, pageSize: Number(event.target.value) })}
        >
          {sizes.map(size => <MenuItem key={size} value={size}>{size}</MenuItem>)}
        </TextField>
        <Typography variant='body2'>
          {total ? `${page * pageSize + 1}–${Math.min(total, (page + 1) * pageSize)}` : '0'} of {total}
        </Typography>
      </Stack>
      <Pagination
        aria-label='Register pages'
        size='small'
        siblingCount={0}
        count={Math.max(1, Math.ceil(total / pageSize))}
        page={page + 1}
        onChange={(_, number) => api.current.setPage(number - 1)}
      />
    </Stack>
  )
}

function CustomTable<T extends GridValidRowModel>({
  'aria-label': label,
  rows,
  columns,
  loading = false,
  getRowId,

  // Client Toggles
  checkBoxSelection = false,
  showToolbar = false,
  disableColumnResize = false,

  // server props
  paginationMode,
  sortingMode,
  filterMode,
  rowCount,
  paginationModel,
  onPaginationModelChange,
  sortModel,
  onSortModelChange,
  isRowSelectable,
  getRowClassName,
  rowSelectionModel,
  onRowSelectionModelChange,
  disableRowSelectionOnClick,

  // row props
  getRowHeight,

  // Advanced
  slots,
  slotProps,
  sx
}: Props<T>) {
  /**
   * MUI DataGrid has been noisy during hydration in local development for this
   * project. Waiting for mount keeps the shared wrapper stable for feature
   * pages until that upstream issue is cleaned up.
   */
  const [mounted, setMounted] = useState(false)

  useEffect(() => {
    setMounted(true)
  }, [])

  if (!mounted) return null

  return (
    <DataGrid
      aria-label={label}
      rows={rows}
      columns={columns}
      getRowId={getRowId}
      checkboxSelection={checkBoxSelection}
      loading={loading}
      showToolbar={showToolbar}
      paginationMode={paginationMode}
      sortingMode={sortingMode}
      filterMode={filterMode}
      rowCount={rowCount}
      paginationModel={paginationModel}
      onPaginationModelChange={onPaginationModelChange}
      sortModel={sortModel}
      onSortModelChange={onSortModelChange}
      isRowSelectable={isRowSelectable}
      getRowClassName={getRowClassName}
      rowSelectionModel={rowSelectionModel}
      onRowSelectionModelChange={onRowSelectionModelChange}
      disableRowSelectionOnClick={disableRowSelectionOnClick}
      initialState={{
        pagination: { paginationModel: { pageSize: 10 } }
      }}
      getRowHeight={getRowHeight}
      disableColumnResize={disableColumnResize}
      pageSizeOptions={sizes}
      slots={paginationMode === 'server' && !slots?.footer ? { pagination: ServerPages, ...slots } : slots}
      slotProps={{
        toolbar: {
          // Give every table the same quick-filter behavior unless a page
          // explicitly overrides it.
          showQuickFilter: true,
          quickFilterProps: { debounceMs: 500 }
        },
        ...slotProps
      }}
      sx={{
        width: '100%',
        border: 0,
        backgroundColor: 'transparent',
        p: { xs: 2, sm: 5 },
        '& .MuiDataGrid-cell': { display: 'flex', alignItems: 'center' },
        '& .MuiDataGrid-cell--textLeft': { justifyContent: 'flex-start' },
        '& .MuiDataGrid-cell--textRight': { justifyContent: 'flex-end', fontVariantNumeric: 'tabular-nums' },
        '& .MuiDataGrid-cell--textCenter': { justifyContent: 'center' },
        '& .MuiDataGrid-toolbarQuickFilter': {
          marginRight: 'auto',
          order: -1
        },
        ...sx
      }}
    />
  )
}

export default CustomTable
