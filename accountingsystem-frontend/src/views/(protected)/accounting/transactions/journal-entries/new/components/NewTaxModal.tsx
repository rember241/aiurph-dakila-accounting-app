import { Controller, useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'

import {
  Box,
  DialogContentText,
  FormControlLabel,
  FormHelperText,
  InputAdornment,
  Stack,
  Switch,
  TextField
} from '@mui/material'

import { QuickSetupDialog } from './QuickSetupDialog'
import { JournalInputVatChoice } from '@views/(protected)/accounting/setup/taxes/components/JournalInputVatChoice'

import type { TaxFormValues, TaxSubmitValues } from '@/features/(protected)/accounting/setup/taxes/model/taxes.types'
import { CreateTaxSchema } from '@/features/(protected)/accounting/setup/taxes/model/taxes.schema'
import { numberInputFormatter } from '@/utils/numberInputFormatter'

// Props to pass to this functional component
interface ModalProps {
  open: boolean
  onClose: () => void
  onSubmit: (newFundSource: TaxSubmitValues) => void | Promise<void>
  isSubmitting: boolean
}

// Default form values
const defaultValues: TaxFormValues = {
  name: '',
  rate: '',
  journalInputVat: false,
  status: 'active'
}

function NewTaxModal({ open, onClose, onSubmit, isSubmitting }: ModalProps) {
  // Form hook
  const {
    reset,
    control,
    register,
    handleSubmit,
    formState: { errors, isDirty, isSubmitting: validating }
  } = useForm<TaxFormValues>({
    resolver: zodResolver(CreateTaxSchema),
    defaultValues: defaultValues
  })

  return (
    <QuickSetupDialog
      title='Add New Tax Rate'
      open={open}
      dirty={isDirty}
      submitting={isSubmitting || validating}
      reset={reset}
      close={onClose}
      submit={handleSubmit(data => onSubmit(data as TaxSubmitValues))}
    >
      <Stack
        gap={5}
        onSubmit={event => event.preventDefault()}
        component={'form'}
        alignItems='stretch'
        justifyContent='flex-start'
      >
        {/* Tax Name */}
        <Stack gap={2}>
          <DialogContentText>Tax Name</DialogContentText>
          <TextField
            placeholder='Enter a tax name'
            error={!!errors.name}
            disabled={isSubmitting || validating}
            {...register('name')}
            helperText={errors.name?.message}
          />
        </Stack>

        {/* Tax rate */}
        <Stack gap={2}>
          <DialogContentText>Tax Rate</DialogContentText>
          <TextField
            placeholder="Enter the tax's rate"
            error={!!errors.rate}
            disabled={isSubmitting || validating}
            helperText={errors.rate?.message}
            {...register('rate', {
              onChange: numberInputFormatter
            })}
            slotProps={{
              input: { endAdornment: <InputAdornment position='end'>&#37;</InputAdornment> }
            }}
          />
        </Stack>

        <JournalInputVatChoice control={control} disabled={isSubmitting || validating} />

        {/* Tax Status */}
        <Controller
          name='status'
          control={control}
          render={({ field }) => (
            <Box>
              <FormControlLabel
                disabled={isSubmitting || validating}
                label={`${field.value === 'active' ? 'Active' : 'Inactive'} Tax Rate`}
                control={
                  <Switch
                    size='medium'
                    id='tax-status'
                    checked={field.value === 'active'}
                    onChange={(_, checked) => field.onChange(checked ? 'active' : 'inactive')}
                  />
                }
              />
              <FormHelperText>Inactive rates are unavailable for new selections.</FormHelperText>
            </Box>
          )}
        />
      </Stack>
    </QuickSetupDialog>
  )
}

export default NewTaxModal
