import { useEffect, useRef } from 'react'

import { Autocomplete, Button, TableCell, TableRow } from '@mui/material'
import TextField from '@mui/material/TextField'
import IconButton from '@mui/material/IconButton'
import type { Control, UseFormRegister } from 'react-hook-form'
import { useWatch, Controller } from 'react-hook-form'

import { darken, lighten, styled } from '@mui/material/styles'

import type { TaxColumn } from '@/features/(protected)/accounting/setup/taxes/model/taxes.types'
import type { AccountGroup } from '@/features/(protected)/accounting/setup/chart-of-accounts/model/accounts.types'
import { journalVatBase, journalVatRate, type JournalLineIssue } from '@/features/(protected)/accounting/transactions/journal-entries/model/journal-balance'

// Props passed to the functional component
interface JournalItemRowProps {
  issue?: JournalLineIssue
  index: number
  isLastRow: boolean
  isSubmitting: boolean
  isSuccess: boolean
  onAppend: () => void
  isDeleteDisabled: boolean
  availableTaxes: TaxColumn[]
  handleRemoveRow: () => void
  availableAccounts: AccountGroup[]
  control: Control<any>
  register: UseFormRegister<any>
  shouldAutoFocus: boolean
}

function JournalItemRow({
  issue,
  index,
  control,
  register,
  onAppend,
  isLastRow,
  isSubmitting,
  isSuccess,
  availableTaxes,
  handleRemoveRow,
  isDeleteDisabled,
  availableAccounts,
  shouldAutoFocus
}: JournalItemRowProps) {
  // Used to target the account Autocomplete component
  const accountRef = useRef<HTMLInputElement>(null)

  // Header style for the grouped account options
  const GroupHeader = styled('div')(({ theme }) => ({
    position: 'sticky',
    top: '-8px',
    padding: '5px 10px',
    color: 'white',
    backgroundColor: lighten(theme.palette.primary.light, 0.85),
    ...theme.applyStyles('dark', {
      backgroundColor: darken(theme.palette.primary.dark, 0)
    })
  }))

  // Menu item style for the grouped account options
  const GroupItems = styled('ul')({
    padding: 0
  })

  // Focus the account field automatically when a new row is added
  useEffect(() => {
    if (index > 1 && shouldAutoFocus && accountRef.current) accountRef.current.focus()
  }, [index, shouldAutoFocus])

  // Watch debit value
  const debitValue = useWatch({
    control,
    name: `journalItems.${index}.debit`
  })

  // Watch credit value
  const creditValue = useWatch({
    control,
    name: `journalItems.${index}.credit`
  })

  const accountId = useWatch({ control, name: `journalItems.${index}.accountId` })
  const eligible = journalVatBase({ accountId, debit: debitValue, credit: creditValue }, availableAccounts)
  const vatOptions = eligible ? availableTaxes.filter(journalVatRate) : []

  // Boolean flags to determine which field to disable when another has a value already
  const hasDebit = Number(debitValue) > 0
  const hasCredit = Number(creditValue) > 0
  const debitError = issue?.field === 'debit' || issue?.field === 'both'
  const creditError = issue?.field === 'credit' || issue?.field === 'both'
  const errorId = `journal-line-${index}-error`

  return (
    <TableRow>
      <TableCell sx={{ borderBottom: isLastRow ? theme => `1px solid ${theme.palette.divider}` : 'none' }}>
        <Controller
          name={`journalItems.${index}.accountId`}
          control={control}
          render={({ field: { onChange, value }, fieldState }) => (
            <Autocomplete
              openOnFocus
              size='small'
              options={availableAccounts}
              disabled={isSubmitting || isSuccess}
              groupBy={option => option.coreType}
              getOptionLabel={account => `(${account.code}) ${account.name}`}
              onChange={(_, account) => onChange(account ? account.id : '')}
              isOptionEqualToValue={(account, value) => account.id === value.id}
              value={availableAccounts.find(account => account.id === value) || null}
              renderGroup={params => (
                <li key={params.key}>
                  <GroupHeader>{params.group}</GroupHeader>
                  <GroupItems>{params.children}</GroupItems>
                </li>
              )}
              renderInput={params => (
                <TextField
                  {...params}
                  inputRef={accountRef}
                  error={!!fieldState.error}
                  helperText={fieldState.error && 'Choose an account.'}
                  placeholder='Select account'
                />
              )}
            />
          )}
        />
      </TableCell>

      <TableCell sx={{ borderBottom: isLastRow ? theme => `1px solid ${theme.palette.divider}` : 'none' }}>
        <TextField
          {...register(`journalItems.${index}.description`)}
          fullWidth
          size='small'
          disabled={isSubmitting || isSuccess}
          placeholder='Max. 250 characters'
        />
      </TableCell>

      <TableCell sx={{ borderBottom: isLastRow ? theme => `1px solid ${theme.palette.divider}` : 'none' }}>
        <Controller
          name={`journalItems.${index}.taxId`}
          control={control}
          render={({ field: { onChange, value } }) => {
            const selected = vatOptions.find(tax => tax.id === value)

            if (value && !selected) {
              return (
                <>
                  <Button disabled={isSubmitting || isSuccess} color='error' onClick={() => onChange('')}>
                    Clear unavailable VAT · line {index + 1}
                  </Button>
                  {issue?.field === 'taxId' && <div role='alert'>{issue.error}</div>}
                </>
              )
            }

            return (
              <Autocomplete
                openOnFocus
                size='small'
                options={vatOptions}
                disabled={!eligible || isSubmitting || isSuccess}
                noOptionsText='No active journal input VAT rates'
                getOptionLabel={tax => `${tax.name} [${tax.rate}%]`}
                value={selected ?? null}
                isOptionEqualToValue={(tax, value) => tax.id === value.id}
                renderInput={params => (
                  <TextField
                    {...params}
                    label={`Input VAT · line ${index + 1}`}
                    helperText={!eligible && 'Expense debits only'}
                    placeholder='Optional'
                  />
                )}
                onChange={(_, tax) => onChange(tax?.id ?? '')}
              />
            )
          }}
        />
      </TableCell>

      <TableCell
        align='right'
        sx={{ borderBottom: isLastRow ? theme => `1px solid ${theme.palette.divider}` : 'none' }}
      >
        <TextField
          fullWidth
          size='small'
          disabled={(!issue && hasCredit) || isSubmitting || isSuccess}
          {...register(`journalItems.${index}.debit`)}
          error={debitError}
          helperText={debitError && issue.error}
          slotProps={{
            formHelperText: { id: errorId, role: 'status' },
            htmlInput: {
              'aria-label': `Debit, line ${index + 1}`,
              'aria-describedby': debitError ? errorId : undefined,
              type: 'text',
              inputMode: 'decimal',
              style: { textAlign: 'right' }
            }
          }}
          onFocus={e => e.target.select()}
          onKeyDown={keyboardEvent => {
            // Append new row when 'Tab' is pressed
            if (keyboardEvent.key === 'Tab' && !keyboardEvent.shiftKey && !issue && hasDebit && isLastRow) {
              keyboardEvent.preventDefault()
              onAppend()
            }
          }}
        />
      </TableCell>

      <TableCell
        align='right'
        sx={{ borderBottom: isLastRow ? theme => `1px solid ${theme.palette.divider}` : 'none' }}
      >
        <TextField
          fullWidth
          size='small'
          disabled={(!issue && hasDebit) || isSubmitting || isSuccess}
          {...register(`journalItems.${index}.credit`)}
          error={creditError}
          helperText={issue?.field === 'credit' && issue.error}
          slotProps={{
            formHelperText: { id: errorId, role: 'status' },
            htmlInput: {
              'aria-label': `Credit, line ${index + 1}`,
              'aria-describedby': creditError ? errorId : undefined,
              type: 'text',
              inputMode: 'decimal',
              style: { textAlign: 'right' }
            }
          }}
          onFocus={e => e.target.select()}
          onKeyDown={keyboardEvent => {
            // Append new row when 'Tab' is pressed
            if (keyboardEvent.key === 'Tab' && !keyboardEvent.shiftKey && !issue && isLastRow) {
              keyboardEvent.preventDefault()
              onAppend()
            }
          }}
        />
      </TableCell>

      <TableCell
        align='center'
        sx={{ borderBottom: isLastRow ? theme => `1px solid ${theme.palette.divider}` : 'none' }}
      >
        <IconButton
          size='small'
          color='error'
          aria-label={`Remove line ${index + 1}`}
          onClick={handleRemoveRow}
          disabled={isDeleteDisabled || isSubmitting || isSuccess}
        >
          <i className='bx bx-trash' />
        </IconButton>
      </TableCell>
    </TableRow>
  )
}

export default JournalItemRow
