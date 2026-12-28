import { Box, Checkbox, FormControlLabel, FormHelperText } from '@mui/material'
import { Controller, type Control } from 'react-hook-form'

import type { TaxFormValues } from '@/features/(protected)/accounting/setup/taxes/model/taxes.types'

export function JournalInputVatChoice({
  control,
  disabled,
  used
}: {
  control: Control<TaxFormValues>
  disabled: boolean
  used?: boolean
}) {
  return (
    <Box>
      <Controller
        name='journalInputVat'
        control={control}
        render={({ field }) => (
          <FormControlLabel
            label='Recoverable input VAT for manual journals only'
            disabled={disabled}
            control={<Checkbox checked={field.value === true} onChange={(_, checked) => field.onChange(checked)} />}
          />
        )}
      />
      <FormHelperText>
        Check to allow manual selection on positive expense debits only. Unchecked rates are unavailable in journals.
        Use a separate rate for input VAT (e.g. Input VAT 12%).
      </FormHelperText>
      {used !== undefined && (
        <FormHelperText>
          {used
            ? 'Saving archives this used rate and creates a replacement. History stays unchanged. Review drafts using the old rate.'
            : 'Saving updates this unused rate in place.'}
        </FormHelperText>
      )}
    </Box>
  )
}
