import { useEffect } from 'react'

import { Box, Button, FormControlLabel, FormHelperText, Stack, Switch, TextField, Typography } from '@mui/material'

import InputAdornment from '@mui/material/InputAdornment'

import { Controller, useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'

import type {
  TaxColumn,
  TaxFormValues,
  TaxSubmitValues
} from '@/features/(protected)/accounting/setup/taxes/model/taxes.types'
import { CreateTaxSchema } from '@/features/(protected)/accounting/setup/taxes/model/taxes.schema'
import { numberInputFormatter } from '@/utils/numberInputFormatter'
import DrawerActions from '@components/app/DrawerActions'
import { JournalInputVatChoice } from './JournalInputVatChoice'

// Props passed into the TaxForm component
interface TaxFormProps {
  isSubmitting: boolean
  handleClose: () => void
  taxToEdit: TaxColumn | null
  onCreate: (newTax: TaxSubmitValues) => void
  onEdit: (modifiedTax: TaxSubmitValues) => void
}

// Default form values
const defaultValues: TaxFormValues = {
  name: '',
  rate: '',
  journalInputVat: false,
  status: 'active'
}

function TaxForm({ onEdit, onCreate, taxToEdit, handleClose, isSubmitting }: TaxFormProps) {
  // Form hook
  const {
    reset,
    control,
    register,
    handleSubmit,
    formState: { errors, isDirty }
  } = useForm<TaxFormValues>({
    resolver: zodResolver(CreateTaxSchema),
    defaultValues: defaultValues
  })

  // Populate the fields with the data of the tax to edit if taxToEdit !== null
  useEffect(() => {
    if (taxToEdit) {
      reset({ ...taxToEdit, journalInputVat: taxToEdit.journalInputVat === true })
    } else reset(defaultValues)
  }, [taxToEdit, reset])

  return (
    <Stack
      component='form'
      justifyContent='space-between'
      sx={{ minHeight: '100%', p: 5, gap: 4 }}
      onSubmit={handleSubmit(data => {
        if (!isDirty || isSubmitting) return
        if (taxToEdit) onEdit(data as TaxSubmitValues)
        else onCreate(data as TaxSubmitValues)
      })}
    >
      {/* Fields */}
      <Stack spacing={5}>
        <Typography variant='h5'>Tax Details</Typography>

        {/* Tax Name */}
        <TextField
          label='Name'
          error={!!errors.name}
          disabled={isSubmitting}
          {...register('name')}
          helperText={errors.name?.message}
          slotProps={{
            inputLabel: { shrink: true }
          }}
        />

        {/* Tax Rate */}
        <TextField
          label='Rate'
          error={!!errors.rate}
          disabled={isSubmitting}
          helperText={errors.rate?.message}
          {...register('rate', {
            onChange: numberInputFormatter
          })}
          slotProps={{
            inputLabel: { shrink: true },
            input: { endAdornment: <InputAdornment position='end'>&#37;</InputAdornment> }
          }}
        />

        <JournalInputVatChoice control={control} disabled={isSubmitting} used={taxToEdit?.isUsed} />

        {/* Tax Status */}
        <Controller
          name='status'
          control={control}
          render={({ field }) => (
            <Box>
              <FormControlLabel
                disabled={isSubmitting}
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

      {/* Buttons */}
      <DrawerActions>
        {/* Create Button */}
        <Button type='submit' variant='contained' disabled={!isDirty || isSubmitting}>
          {taxToEdit ? 'Edit' : 'Create'}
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

export default TaxForm
