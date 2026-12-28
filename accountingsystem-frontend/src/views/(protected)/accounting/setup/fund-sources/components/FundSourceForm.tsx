import { useEffect } from 'react'

import { Controller, useForm } from 'react-hook-form'

import { zodResolver } from '@hookform/resolvers/zod'

import {
  Alert,
  Box,
  Button,
  FormControlLabel,
  FormHelperText,
  Stack,
  Switch,
  TextField,
  Typography
} from '@mui/material'

import type {
  FundSourceColumn,
  FundSourceFormValues,
  FundSourceSubmitValues
} from '@/features/(protected)/accounting/setup/fund-sources/model/fund-sources.types'

import { CreateFundSourceSchema } from '@/features/(protected)/accounting/setup/fund-sources/model/fund-sources.schema'
import DrawerActions from '@components/app/DrawerActions'

// Props passed into the FundSourceForm component
interface FundSourceFormProps {
  isSubmitting: boolean
  handleClose: () => void
  fundSourceToEdit: FundSourceColumn | null
  errorText?: string | null
  onCreate: (newFundSource: FundSourceSubmitValues) => void
  onEdit: (modifiedFundSource: FundSourceSubmitValues) => void
}

// Default form values
const defaultValues: FundSourceFormValues = {
  name: '',
  status: 'active'
}

function FundSourceForm({
  onEdit,
  onCreate,
  handleClose,
  isSubmitting,
  fundSourceToEdit,
  errorText
}: FundSourceFormProps) {
  // Form hook
  const {
    reset,
    control,
    register,
    handleSubmit,
    formState: { errors, isDirty }
  } = useForm<FundSourceFormValues>({
    resolver: zodResolver(CreateFundSourceSchema),
    defaultValues: defaultValues
  })

  // Populate the fields with the data of the fund source to edit if fundSourceToEdit !== null
  useEffect(() => {
    if (fundSourceToEdit) {
      reset(fundSourceToEdit)
    } else reset(defaultValues)
  }, [fundSourceToEdit, reset])

  return (
    <Stack
      onSubmit={handleSubmit(data => {
        if (!isDirty || isSubmitting) return
        if (fundSourceToEdit) onEdit(data)
        else onCreate(data)
      })}
      component={'form'}
      alignItems='stretch'
      justifyContent='space-between'
      sx={{ minHeight: '100%', p: 5, gap: 4 }}
    >
      {/* Fields */}
      <Stack spacing={4}>
        <Typography variant='h5'>Fund Source Details</Typography>

        {errorText && <Alert severity='error'>{errorText}</Alert>}

        {fundSourceToEdit && fundSourceToEdit.usageCount > 0 && (
          <Alert severity='info'>
            Used in {fundSourceToEdit.usageCount}{' '}
            {fundSourceToEdit.usageCount === 1 ? 'journal entry' : 'journal entries'}. Renaming updates every entry in
            place; no new record is created.
          </Alert>
        )}

        {/* Fund Source Name */}
        <TextField
          label='Name'
          disabled={isSubmitting}
          error={!!errors.name}
          helperText={
            errors.name?.message ?? 'Shown in journal entry pickers, e.g. General Fund, SEF or a donor grant.'
          }
          {...register('name')}
          slotProps={{
            inputLabel: { shrink: true },
            htmlInput: { maxLength: 120 }
          }}
        />

        {/* Fund Source Status */}
        <Controller
          name='status'
          control={control}
          render={({ field }) => (
            <Box>
              <FormControlLabel
                disabled={isSubmitting}
                label={`${field.value === 'active' ? 'Active' : 'Inactive'} Fund Source`}
                control={
                  <Switch
                    size='medium'
                    id='fund-source-status'
                    checked={field.value === 'active'}
                    onChange={(_, checked) => field.onChange(checked ? 'active' : 'inactive')}
                  />
                }
              />
              <FormHelperText>
                Inactive fund sources stay in history but cannot be selected for new journal entries.
              </FormHelperText>
            </Box>
          )}
        />
      </Stack>

      {/* Buttons */}
      <DrawerActions>
        {/* Create / Save Button */}
        <Button type='submit' variant='contained' disabled={!isDirty || isSubmitting}>
          {fundSourceToEdit ? 'Save changes' : 'Create'}
        </Button>

        {/* Close Button */}
        <Button
          color='secondary'
          disabled={isSubmitting}
          onClick={() => {
            reset(defaultValues)
            handleClose()
          }}
        >
          Cancel
        </Button>
      </DrawerActions>
    </Stack>
  )
}

export default FundSourceForm
