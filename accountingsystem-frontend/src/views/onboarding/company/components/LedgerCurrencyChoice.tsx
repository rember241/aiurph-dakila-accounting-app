import { FormControlLabel, Radio, RadioGroup, Stack, Typography } from '@mui/material'

import type { CompanyOnboardingFormValues } from '@/features/onboarding/model/company-onboarding.types'

type Choice = CompanyOnboardingFormValues['ledgerCurrency']

// This is a review-screen selection only. The API must not default a missing declaration.
export const initialCurrencyChoice = 'PHP'

export function createCompanyLabel(value: Choice) {
  return value === 'PHP' ? 'Confirm PHP and create company' : 'Create company without confirming currency'
}

export default function LedgerCurrencyChoice({ value, onChange, disabled, error }: {
  value: Choice
  onChange: (choice: Choice) => void
  disabled: boolean
  error?: string
}) {
  const errorProps = error ? { 'aria-invalid': true, 'aria-describedby': 'ledger-currency-error' } : {}

  return (
    <Stack spacing={1}>
      <Typography id='ledger-currency-label' fontWeight={600}>Ledger currency</Typography>
      <Typography id='ledger-currency-help' variant='body2'>
        Choose PHP only if all company books will use Philippine pesos. If you’re unsure or use another currency,
        leave it unconfirmed. The owner can review this later in Accounting Setup.
      </Typography>
      <RadioGroup
        aria-labelledby='ledger-currency-label'
        aria-describedby={error ? 'ledger-currency-help ledger-currency-error' : 'ledger-currency-help'}
        aria-invalid={error ? true : undefined}
        name='ledgerCurrency'
        value={value === 'PHP' ? 'PHP' : 'unconfirmed'}
        onChange={(_, selection) => onChange(selection === 'PHP' ? 'PHP' : null)}
        sx={{
          '& label': { minHeight: 44, mr: 0 },
          '& .Mui-focusVisible': { outline: '2px solid var(--mui-palette-text-primary)' },
          '& .MuiRadio-root:not(.Mui-checked):not(.Mui-disabled) svg path': { stroke: 'var(--mui-palette-text-primary)' }
        }}
      >
        <FormControlLabel
          disabled={disabled}
          value='PHP'
          control={<Radio slotProps={{ input: errorProps }} />}
          label='Philippine peso (PHP)'
        />
        <FormControlLabel
          disabled={disabled}
          value='unconfirmed'
          control={<Radio slotProps={{ input: errorProps }} />}
          label='Leave unconfirmed'
        />
      </RadioGroup>
      {error && <Typography id='ledger-currency-error' role='alert'>{error}</Typography>}
    </Stack>
  )
}
