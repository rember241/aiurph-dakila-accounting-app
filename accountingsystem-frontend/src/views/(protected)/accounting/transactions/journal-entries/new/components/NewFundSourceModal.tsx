import { Controller, useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'

import { Box, DialogContentText, FormControlLabel, FormHelperText, Stack, Switch, TextField } from '@mui/material'

import { QuickSetupDialog } from './QuickSetupDialog'

import type {
  FundSourceFormValues,
  FundSourceSubmitValues
} from '@/features/(protected)/accounting/setup/fund-sources/model/fund-sources.types'

import { CreateFundSourceSchema } from '@/features/(protected)/accounting/setup/fund-sources/model/fund-sources.schema'

// Props to pass to this functional component
interface ModalProps {
  open: boolean
  onClose: () => void
  onSubmit: (newFundSource: FundSourceSubmitValues) => void | Promise<void>
  isSubmitting: boolean
}

// Default form values
const defaultValues: FundSourceFormValues = {
  name: '',
  status: 'active'
}

function NewFundSourceModal({ open, onClose, onSubmit, isSubmitting }: ModalProps) {
  // Form hook
  const {
    reset,
    control,
    register,
    handleSubmit,
    formState: { errors, isDirty, isSubmitting: validating }
  } = useForm<FundSourceFormValues>({
    resolver: zodResolver(CreateFundSourceSchema),
    defaultValues: defaultValues
  })

  return (
    <QuickSetupDialog
      title='Add New Fund Source'
      open={open}
      dirty={isDirty}
      submitting={isSubmitting || validating}
      reset={reset}
      close={onClose}
      submit={handleSubmit(data => onSubmit(data as FundSourceSubmitValues))}
    >
      <Stack
        gap={5}
        onSubmit={event => event.preventDefault()}
        component={'form'}
        alignItems='stretch'
        justifyContent='flex-start'
      >
        {/* Fund Source Name */}
        <Stack gap={2}>
          <DialogContentText>Fund Source Name</DialogContentText>
          <TextField
            placeholder='Enter a fund source name'
            error={!!errors.name}
            disabled={isSubmitting || validating}
            {...register('name')}
            helperText={errors.name?.message}
          />
        </Stack>

        {/* Status */}
        <Controller
          name='status'
          control={control}
          render={({ field }) => (
            <Box>
              <FormControlLabel
                disabled={isSubmitting || validating}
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
              <FormHelperText>Inactive fund sources cannot be used when creating journal entries</FormHelperText>
            </Box>
          )}
        />
      </Stack>
    </QuickSetupDialog>
  )
}

export default NewFundSourceModal
