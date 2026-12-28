'use client'

import { useCallback, useEffect, useMemo, useRef, useState } from 'react'

import Link from 'next/link'

import { toast, ToastContainer } from 'react-toastify'
import {
  Alert,
  Button,
  Dialog,
  DialogActions,
  DialogContent,
  DialogContentText,
  DialogTitle,
  Paper,
  Stack
} from '@mui/material'

import type { GridPaginationModel, GridSortModel } from '@mui/x-data-grid'

import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import { useSetupReadCompanyId } from '@/features/(protected)/accounting/setup/setup-company'

import CustomPageHeader from '@components/app/CustomPageHeader'
import CustomDrawer from '@components/app/Accounting/CustomDrawer'
import {
  useCreateFundSourceMutation,
  useDeleteFundSourceMutation,
  useEditFundSourceMutation,
  useFundSourcesQuery
} from '@/features/(protected)/accounting/setup/fund-sources/api/fund-sources.queries'
import { fundSourceError } from '@/features/(protected)/accounting/setup/fund-sources/api/fund-sources.api'
import getFundSourceColumns from '@views/(protected)/accounting/setup/fund-sources/components/FundSourceColumns'
import FundSourceForm from '@views/(protected)/accounting/setup/fund-sources/components/FundSourceForm'
import FundSourceActivityDrawer from '@views/(protected)/accounting/setup/fund-sources/components/FundSourceActivityDrawer'

import CustomTable from '@components/app/CustomTable'
import type {
  FundSourceColumn,
  FundSourceStatus,
  FundSourceSubmitValues
} from '@/features/(protected)/accounting/setup/fund-sources/model/fund-sources.types'
import { useDebouncedValue } from '@/hooks/useDebouncedValue'
import { ACTIVE_STATUS_FILTERS } from '@components/app/Accounting/FilterTabs'
import StatusFilters from '@components/app/StatusFilters'
import PromptUserCard from '@components/app/Accounting/PromptUserCard'

function FundSourcesPage() {
  const companyId = useSetupReadCompanyId([APP_ABILITIES.accountingRead, APP_ABILITIES.journalRead])

  if (!companyId) return <Alert severity='info'>Fund sources require access to the active company.</Alert>

  return <CompanyFundSourcesPage key={companyId} />
}

function CompanyFundSourcesPage() {
  const { can } = useCurrentTenantAccess()
  const canCreate = can(APP_ABILITIES.accountingCreate)
  const canEdit = can(APP_ABILITIES.accountingWrite)
  const canDelete = can(APP_ABILITIES.accountingDelete)

  // Fund source drawer state
  const [isDrawerOpen, setIsDrawerOpen] = useState<boolean>(false)

  // Remounts the form so a previous create/edit never leaks into the next open
  const [formKey, setFormKey] = useState<number>(0)

  // A delete can finish after dismissal while another fund is open for editing.
  const [deleting, setDeleting] = useState<FundSourceColumn | null>(null)
  const register = useRef<HTMLDivElement>(null)
  const newFundButton = useRef<HTMLButtonElement>(null)
  const closeDeleteButton = useRef<HTMLButtonElement>(null)

  const [selectedFundSource, setSelectedFundSource] = useState<FundSourceColumn | null>(null)

  // The fund source whose read-only activity drawer is open
  const [activityFundSource, setActivityFundSource] = useState<FundSourceColumn | null>(null)

  // For submitting a new fund source
  const {
    mutateAsync: createFundSource,
    isPending: isCreateFundSourcePending,
    error: createFundSourceError
  } = useCreateFundSourceMutation()

  // For editing a fund source
  const {
    mutateAsync: editFundSource,
    isPending: isEditFundSourcePending,
    error: editFundSourceError
  } = useEditFundSourceMutation()

  // For deleting a fund source
  const {
    mutateAsync: deleteFundSource,
    isPending: isDeleteFundSourcePending,
    variables: submittedFundId,
    isSuccess: deleted
  } = useDeleteFundSourceMutation()

  // For searching
  const [searchText, setSearchText] = useState<string>('')
  const debouncedSearchText = useDebouncedValue(searchText, 400)

  // For filtering
  const [status, setStatus] = useState<FundSourceStatus | ''>('')

  // For sorting
  const [sortModel, setSortModel] = useState<GridSortModel>([{ field: 'name', sort: undefined }])

  // For pagination
  const [paginationModel, setPaginationModel] = useState<GridPaginationModel>({ page: 0, pageSize: 10 })

  // "Dirty" state of the page to flag if search/filters are applied
  const areFiltersApplied = debouncedSearchText.length > 0 || status !== ''

  // Return the user to the first page in the table when searching, sorting, or filtering
  useEffect(() => {
    setPaginationModel(prev => ({ ...prev, page: 0 }))
  }, [searchText, status, sortModel])

  // Retire a used fund source without breaking its journal history
  const handleDeactivate = useCallback(
    async (fundSourceRow: FundSourceColumn) => {
      if (!canEdit || isEditFundSourcePending) return

      try {
        await editFundSource({
          id: fundSourceRow.id,
          data: { name: fundSourceRow.name, status: 'inactive' }
        })
        toast.success('Fund source set to inactive')
      } catch (error) {
        toast.error(fundSourceError(error, 'Error updating fund source'))
      }
    },
    [canEdit, editFundSource, isEditFundSourcePending]
  )

  // Load the fund source columns
  const columns = useMemo(
    () =>
      getFundSourceColumns({
        onEdit: canEdit
          ? fundSourceRow => {
              setSelectedFundSource(fundSourceRow)
              setIsDrawerOpen(true)
            }
          : undefined,
        onDelete: canDelete ? setDeleting : undefined,
        deleting: isDeleteFundSourcePending,
        onDeactivate: canEdit ? handleDeactivate : undefined,
        onViewActivity: fundSourceRow => setActivityFundSource(fundSourceRow)
      }),
    [canEdit, canDelete, handleDeactivate, isDeleteFundSourcePending]
  )

  // Fetch fund sources
  const fundSources = useFundSourcesQuery({
    isPaginated: true,
    search: debouncedSearchText,
    status: status,
    perPage: paginationModel.pageSize,
    sort: sortModel[0]?.field ?? 'name',
    currentPage: paginationModel.page + 1, // The +1 is for Laravel's 1-based index on its pages
    order: sortModel[0]?.sort?.toString() ?? 'asc'
  })

  // Function to close the fund source drawer
  const handleClose = () => {
    setIsDrawerOpen(false)
    setSelectedFundSource(null)
    setFormKey(key => key + 1)
  }

  // Function to handle submission of a new fund source
  const handleCreate = async (newFundSource: FundSourceSubmitValues) => {
    if (!canCreate) return

    try {
      await createFundSource(newFundSource)
      toast.success('Fund source created!')
      handleClose()
    } catch (error) {
      toast.error(fundSourceError(error, 'Error saving fund source'))
    }
  }

  // Function to handle editing of fund source
  const handleEdit = async (fundSourceData: FundSourceSubmitValues) => {
    if (!canEdit || !selectedFundSource) return

    try {
      await editFundSource({
        id: selectedFundSource.id,
        data: fundSourceData
      })
      toast.success('Fund source updated')
      handleClose()
    } catch (error) {
      toast.error(fundSourceError(error, 'Error editing fund source'))
    }
  }

  const restoreRegisterFocus = useCallback(() => {
    // The grid can keep a deleted row mounted for one more render. Move off
    // that exact trigger before it disappears, but leave a new editor alone.
    const active = document.activeElement

    const onRemovedRow = (isDeleteFundSourcePending || deleted) &&
      submittedFundId && active?.getAttribute('data-delete-fund') === submittedFundId

    if (active === document.body || onRemovedRow) (register.current ?? newFundButton.current)?.focus()
  }, [submittedFundId, isDeleteFundSourcePending, deleted])

  useEffect(() => {
    // A dismissed dialog can finish deleting its trigger after the exit animation.
    if (deleted) restoreRegisterFocus()
  }, [deleted, restoreRegisterFocus])

  const handleDelete = async () => {
    if (!canDelete || !deleting || deleting.usageCount > 0 || isDeleteFundSourcePending) return

    try {
      // Keep Escape inside the dialog when the submit button becomes disabled.
      closeDeleteButton.current?.focus()
      await deleteFundSource(deleting.id)
      toast.success('Fund source deleted successfully!')
      setDeleting(null)
    } catch (error) {
      toast.error(fundSourceError(error, 'Error deleting fund source'))
    }
  }

  const filtersDisabled = fundSources.data?.meta.total === 0 && !areFiltersApplied && !fundSources.isPlaceholderData

  return (
    <>
      {/* Toast Notification */}
      <ToastContainer autoClose={2500} position={'top-center'} pauseOnFocusLoss={false} />

      {/* Fund Source Header */}
      <CustomPageHeader
        title='Fund Sources'
        description='Label the purpose or restriction behind each entry. Fund sources complement cash and equity accounts and keep transactions reportable by fund.'
      >
        <Stack direction='row' gap={2} flexWrap='wrap' sx={{ flexShrink: 0, '& .MuiButton-root': { minHeight: 44 } }}>
          {can(APP_ABILITIES.accountingRead) && (
            <Button
              component={Link}
              href='/accounting/reports/fund-overview'
              prefetch={false}
              variant='outlined'
              startIcon={<i className='bx-wallet' aria-hidden />}
              sx={{ color: 'var(--primary-action-color)' }}
            >
              Fund Overview
            </Button>
          )}
          {canCreate && (
            <Button
              ref={newFundButton}
              variant='contained'
              startIcon={<i className='bx-plus' aria-hidden />}
              onClick={() => {
                setSelectedFundSource(null)
                setIsDrawerOpen(true)
              }}
            >
              New Fund Source
            </Button>
          )}
        </Stack>
      </CustomPageHeader>

      {/* New Fund Source Drawer */}
      <CustomDrawer
        width={450}
        open={isDrawerOpen && (selectedFundSource ? canEdit : canCreate)}
        showCloseButton={!isCreateFundSourcePending && !isEditFundSourcePending}
        onClose={handleClose}
        title={selectedFundSource ? 'Edit Fund Source' : 'Create Fund Source'}
        subtitle={
          selectedFundSource
            ? 'Rename or deactivate this fund source. Renames keep the same record and all linked entries.'
            : 'Define a new fund source for tagging and reporting'
        }
      >
        <FundSourceForm
          key={`${selectedFundSource?.id ?? 'new'}-${formKey}`}
          onCreate={handleCreate}
          handleClose={handleClose}
          fundSourceToEdit={selectedFundSource}
          isSubmitting={isCreateFundSourcePending || isEditFundSourcePending}
          errorText={
            createFundSourceError
              ? fundSourceError(createFundSourceError, 'Could not create the fund source.')
              : editFundSourceError
                ? fundSourceError(editFundSourceError, 'Could not update the fund source.')
                : null
          }
          onEdit={handleEdit}
        />
      </CustomDrawer>

      {/* Read-only posted activity for the selected fund source */}
      <FundSourceActivityDrawer
        key={activityFundSource?.id ?? 'closed'}
        fundSource={activityFundSource}
        open={!!activityFundSource}
        onClose={() => setActivityFundSource(null)}
      />

      <StatusFilters
        mb={4}
        label='Fund source status'
        value={status}
        onChange={setStatus}
        options={ACTIVE_STATUS_FILTERS}
        disabled={filtersDisabled}
        search={{
          label: 'Search fund sources',
          placeholder: 'Search by fund source name',
          value: searchText,
          onChange: setSearchText
        }}
        onReset={
          searchText || status
            ? () => {
                setSearchText('')
                setStatus('')
              }
            : undefined
        }
      />

      {fundSources.isError ? (
        <Alert severity='error' action={<Button onClick={() => void fundSources.refetch()}>Retry</Button>}>
          Unable to load fund sources.
        </Alert>
      ) : canCreate && filtersDisabled ? (
        <PromptUserCard
          icon='bx-wallet-alt'
          mainText='No fund sources found'
          subText='Add one to organize your transaction sources.'
          buttonText='Create Fund Source'
          buttonAction={() => {
            setSelectedFundSource(null)
            setIsDrawerOpen(true)
          }}
        />
      ) : (
        <>
          {/* Table Section */}
          <Paper
            ref={register}
            tabIndex={-1}
            role='region'
            aria-label='Fund source register'
            sx={{ '&:focus-visible': { outline: '2px solid var(--primary-action-color)' } }}
          >
            <CustomTable
              aria-label='Fund sources'
              columns={columns}
              sortingMode='server'
              sortModel={sortModel}
              paginationMode='server'
              loading={fundSources.isFetching || searchText !== debouncedSearchText}
              onSortModelChange={setSortModel}
              paginationModel={paginationModel}
              rows={fundSources.isPlaceholderData || searchText !== debouncedSearchText ? [] : (fundSources.data?.data ?? [])}
              onPaginationModelChange={setPaginationModel}
              rowCount={fundSources?.data?.meta.total ?? 0}
            />
          </Paper>
        </>
      )}

      {/* Delete Confirmation Modal */}
      <Dialog
        open={canDelete && !!deleting}
        onClose={() => setDeleting(null)}
        aria-labelledby='delete-fund-title'
        slotProps={{ transition: { onExited: restoreRegisterFocus } }}
      >
        <DialogTitle id='delete-fund-title'>Delete fund source?</DialogTitle>
        <DialogContent>
          <DialogContentText>
            {isDeleteFundSourcePending ? (
              <span role='status'>Deleting the fund source. Closing this dialog will leave the request running.</span>
            ) : (
              `Delete "${deleting?.name}"? This cannot be undone.`
            )}
          </DialogContentText>
        </DialogContent>
        <DialogActions>
          <Button ref={closeDeleteButton} color='secondary' onClick={() => setDeleting(null)}>
            {isDeleteFundSourcePending ? 'Close' : 'Cancel'}
          </Button>
          <Button color='error' variant='contained' onClick={handleDelete} disabled={isDeleteFundSourcePending}>
            Delete
          </Button>
        </DialogActions>
      </Dialog>
    </>
  )
}

export default FundSourcesPage
