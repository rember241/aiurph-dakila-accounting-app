import { useState } from 'react'

import { Controller, useFieldArray, useForm } from 'react-hook-form'

import { zodResolver } from '@hookform/resolvers/zod'

import {
  Alert,
  Autocomplete,
  Button,
  MenuItem,
  Paper,
  Select,
  Stack,
  Table,
  TableBody,
  TableCell,
  TableFooter,
  TableHead,
  TableRow,
  TextField,
  Typography
} from '@mui/material'

import { DatePicker, LocalizationProvider } from '@mui/x-date-pickers'

import { AdapterDayjs } from '@mui/x-date-pickers/AdapterDayjs'

import dayjs from 'dayjs'

import { journalError, journalIssue, journalPermissions } from '../../components/JournalEditor'

import type {
  CreateEntryFormValues,
  CreateEntrySubmitValues
} from '@/features/(protected)/accounting/transactions/journal-entries/model/journal-entries.types'
import type { FundSourceColumn } from '@/features/(protected)/accounting/setup/fund-sources/model/fund-sources.types'
import type { TaxColumn } from '@/features/(protected)/accounting/setup/taxes/model/taxes.types'

import { CreateJournalEntrySchema } from '@/features/(protected)/accounting/transactions/journal-entries/model/journal-entries.schema'

import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import JournalItemRow from '../../components/JournalItemRow'
import { currencyFormatter } from '@/utils/journal-entries/currencyFormatter'
import { LedgerUnits } from '@components/app/Accounting/LedgerUnits'

import CustomModal from '@components/app/CustomModal'
import type { JournalNumberColumn } from '@/features/(protected)/accounting/setup/transaction-series/model/transaction-series.types'
import { journalBalance } from '@/features/(protected)/accounting/transactions/journal-entries/model/journal-balance'
import type { AccountGroup } from '@/features/(protected)/accounting/setup/chart-of-accounts/model/accounts.types'

// Props to pass into this component
interface FormProps {
  journalNumbers: JournalNumberColumn[]
  fundSources: FundSourceColumn[]
  taxes: TaxColumn[]
  accounts: AccountGroup[]
  blocked: boolean
  error: string
  isSubmitting: boolean
  isSuccess: boolean
  onSubmit: (entryData: CreateEntrySubmitValues) => Promise<void>
  onClose: () => void
  openJournalNumberModal: () => void
  openFundSourceModal: () => void
  openTaxModal: () => void
}

// Default form values
const defaultValues: CreateEntryFormValues = {
  journalNumberId: '',
  date: dayjs(),
  type: 'general',
  fundSourceId: '',
  referenceNumber: '',
  note: '',
  status: '',
  journalItems: [
    { accountId: '', description: '', taxId: '', debit: '0.00', credit: '0.00' },
    { accountId: '', description: '', taxId: '', debit: '0.00', credit: '0.00' }
  ]
}

// Dropdown options for journal type
const journalTypes = [
  {
    label: 'General',
    value: 'general'
  },
  {
    label: 'Adjusting',
    value: 'adjusting'
  },
  {
    label: 'Closing',
    value: 'closing'
  }
]

function CreateJournalEntryForm({
  journalNumbers,
  fundSources,
  taxes,
  accounts,
  blocked,
  error,
  isSubmitting,
  isSuccess,
  onSubmit,
  onClose,
  openJournalNumberModal,
  openFundSourceModal,
  openTaxModal
}: FormProps) {
  const rights = journalPermissions(useCurrentTenantAccess().can)
  const [validationError, setValidationError] = useState('')

  // Form hook
  const {
    watch,
    control,
    register,
    setValue,
    handleSubmit,
    formState: { isDirty, isSubmitting: validating }
  } = useForm<CreateEntryFormValues>({
    resolver: zodResolver(CreateJournalEntrySchema.refine(data => journalBalance(data.journalItems, taxes, accounts).canSubmit)),
    defaultValues: { ...defaultValues, date: dayjs() }
  })

  // Used to work with the dynamic journalItems array
  const { fields, append, remove } = useFieldArray({
    control,
    name: 'journalItems'
  })

  // Function to add a new row in the journal item table
  const handleAddRow = () => append({ accountId: '', description: '', taxId: '', debit: '0.00', credit: '0.00' })

  // Cancel modal state
  const [isCancelModalOpen, setIsCancelModalOpen] = useState<boolean>(false)
  const [isDiscarding, setIsDiscarding] = useState<boolean>(false)

  // The journal number to show in the journal number field
  const numberId = watch('journalNumberId')
  const selectedNumber = journalNumbers.find(item => item.id === numberId)
  const journalNumber = selectedNumber ? String(selectedNumber.startingNumber).padStart(4, '0') : ''

  const entry = watch()

  const {
    errors,
    canSubmit,
    balanceDifference,
    debitSubTotal,
    creditSubTotal,
    taxTotals,
    debitTotalWithTax,
    creditTotalWithTax
  } = journalBalance(entry.journalItems, taxes, accounts)

  const issue = journalIssue(entry, canSubmit, accounts, fundSources, journalNumbers)
  const locked = isSubmitting || isSuccess || validating
  const disabled = !!issue || blocked || locked || !rights.create || !isDirty

  function submit(status: 'posted' | 'draft') {
    if (disabled || (status === 'posted' && !rights.post)) return
    setValidationError('')
    setValue('status', status)
    void handleSubmit(
      data => onSubmit(data as CreateEntrySubmitValues),
      () => setValidationError('Check the date, required fields and line amounts before saving.')
    )().catch(reason => setValidationError(journalError(reason)))
  }

  return (
    <>
      <Stack
        spacing={5}
        onSubmit={event => event.preventDefault()}
        component='form'
        alignItems='stretch'
        justifyContent='flex-start'
      >
        {/* Entry Details */}
        <Paper sx={{ p: 4, gap: 8, display: 'flex', flexDirection: { xs: 'column', md: 'row' } }}>
          {/* Left Column */}
          <Stack spacing={4} sx={{ flex: 2 }}>
            <Stack spacing={2}>
              <Stack direction='row' alignItems='center' justifyContent='space-between'>
                <Typography>Journal #</Typography>
                {rights.setup && (
                  <Button disabled={locked || blocked} onClick={openJournalNumberModal}>
                    + Add Journal Number
                  </Button>
                )}
              </Stack>
              <Stack
                direction='row'
                sx={{ gap: 2, display: 'flex', alignItems: 'center', justifyContent: 'space-between' }}
              >
                <Controller
                  name='journalNumberId'
                  control={control}
                  render={({ field: { onChange, value }, fieldState }) => (
                    <Autocomplete
                      openOnFocus
                      size='small'
                      sx={{ flex: 1 }}
                      options={journalNumbers}
                      disabled={locked}
                      getOptionLabel={journalNumber => journalNumber.prefix}
                      value={journalNumbers.find(journalNumber => journalNumber.id === value) || null}
                      isOptionEqualToValue={(journalNumber, value) => journalNumber.id === value.id}
                      renderInput={params => <TextField {...params} error={!!fieldState.error} placeholder='Prefix' />}
                      onChange={(_, number) => onChange(number?.id ?? '')}
                      renderOption={(props, number) => (
                        <li {...props} key={number.id}>
                          {number.prefix} ({number.name})
                        </li>
                      )}
                    />
                  )}
                />
                -
                <TextField
                  disabled
                  fullWidth
                  size='small'
                  sx={{ flex: 1 }}
                  value={journalNumber}
                  placeholder='Journal Number'
                />
              </Stack>
            </Stack>

            <Stack spacing={2}>
              <LocalizationProvider dateAdapter={AdapterDayjs}>
                <Typography>Entry Date</Typography>
                <Controller
                  name='date'
                  control={control}
                  render={({ field, fieldState }) => (
                    <DatePicker
                      value={field.value}
                      disabled={locked}
                      onChange={newDate => field.onChange(newDate)}
                      slotProps={{
                        textField: {
                          size: 'small',
                          fullWidth: true,
                          error: !!fieldState.error
                        }
                      }}
                    />
                  )}
                />
              </LocalizationProvider>
            </Stack>

            <Stack spacing={2}>
              <Typography>Journal Type</Typography>
              <Controller
                name='type'
                control={control}
                render={({ field, fieldState }) => (
                  <Select {...field} fullWidth size='small' error={!!fieldState.error} disabled={locked}>
                    {journalTypes.map(type => (
                      <MenuItem key={type.value} value={type.value}>
                        {type.label}
                      </MenuItem>
                    ))}
                  </Select>
                )}
              />
            </Stack>

            <Stack spacing={2}>
              <Stack direction='row' alignItems='center' justifyContent='space-between'>
                <Typography>Fund Source</Typography>
                {rights.setup && (
                  <Button disabled={locked || blocked} onClick={openFundSourceModal}>
                    + Add Fund Source
                  </Button>
                )}
              </Stack>
              <Controller
                name='fundSourceId'
                control={control}
                render={({ field: { onChange, value }, fieldState }) => (
                  <Autocomplete
                    openOnFocus
                    size='small'
                    options={fundSources}
                    disabled={locked}
                    getOptionLabel={fundSource => fundSource.name}
                    value={fundSources.find(fundSource => fundSource.id === value) || null}
                    isOptionEqualToValue={(fundSource, value) => fundSource.id === value.id}
                    renderInput={params => (
                      <TextField {...params} error={!!fieldState.error} placeholder='Select fund source' />
                    )}
                    onChange={(_, fund) => onChange(fund?.id ?? '')}
                  />
                )}
              />
            </Stack>

            <Stack spacing={2}>
              <Typography>Reference #</Typography>
              <TextField
                fullWidth
                size='small'
                placeholder='Reference Number'
                disabled={locked}
                {...register('referenceNumber')}
              />
            </Stack>
          </Stack>

          {/* Right Column */}
          <Stack spacing={2} sx={{ flex: 3 }}>
            <Typography>Note</Typography>
            <TextField
              multiline
              {...register('note')}
              disabled={locked}
              placeholder='Max. 500 characters'
              slotProps={{
                htmlInput: { maxLength: 500 }
              }}
              sx={{
                flex: 1,
                '& .MuiInputBase-root': {
                  height: '100%',
                  alignItems: 'flex-start'
                }
              }}
            />
          </Stack>
        </Paper>

        <Stack spacing={2} alignItems='stretch' justifyContent='flex-start'>
          <Typography variant='body2'><LedgerUnits editing /></Typography>
          {entry.type === 'closing' && (
            <Alert severity='info'>Close this fund’s earnings using revenue, expense and equity accounts only.</Alert>
          )}
          {/* Add New Row Button */}
          <Stack direction='row' alignItems='center' justifyContent='flex-start'>
            <Button onClick={handleAddRow} disabled={locked} startIcon={<i className='bx bx-plus' />}>
              Add New Row
            </Button>
            {rights.setup && (
              <Button disabled={locked || blocked} onClick={openTaxModal}>
                + Add Tax Rate
              </Button>
            )}
          </Stack>

          {/* Entry Items Table */}
          <Paper role='region' aria-label='Journal lines' tabIndex={0} sx={{ p: 4, overflowX: 'auto' }}>
            <Table sx={{ minWidth: 930 }}>
              <TableHead sx={{ backgroundColor: theme => theme.palette.background.default }}>
                <TableRow>
                  <TableCell sx={{ width: '20%', fontWeight: 'bold' }}>ACCOUNT</TableCell>
                  <TableCell sx={{ width: '25%', fontWeight: 'bold' }}>DESCRIPTION</TableCell>
                  <TableCell sx={{ width: '15%', fontWeight: 'bold' }}>INPUT VAT</TableCell>
                  <TableCell sx={{ width: '15%', fontWeight: 'bold' }} align='right'>
                    DEBIT
                  </TableCell>
                  <TableCell sx={{ width: '15%', fontWeight: 'bold' }} align='right'>
                    CREDIT
                  </TableCell>
                  <TableCell sx={{ width: '10%', fontWeight: 'bold' }} align='center'>
                    REMOVE
                  </TableCell>
                </TableRow>
              </TableHead>

              <TableBody>
                {fields.map((field, index) => (
                  <JournalItemRow
                    issue={errors[index]}
                    index={index}
                    key={field.id}
                    shouldAutoFocus
                    control={control}
                    register={register}
                    isSuccess={isSuccess}
                    onAppend={handleAddRow}
                    isSubmitting={locked}
                    availableTaxes={taxes}
                    availableAccounts={accounts}
                    isDeleteDisabled={fields.length <= 2}
                    handleRemoveRow={() => remove(index)}
                    isLastRow={index === fields.length - 1}
                  />
                ))}
              </TableBody>

              <TableFooter>
                {/* Sub Total Row */}
                <TableRow>
                  <TableCell
                    colSpan={3}
                    align='right'
                    sx={{
                      fontWeight: 'bold',
                      borderBottom: taxTotals.length !== 0 ? 'none' : theme => `1px solid ${theme.palette.divider}`
                    }}
                  >
                    <Typography variant='subtitle2'>Sub Total</Typography>
                  </TableCell>
                  <TableCell
                    align='right'
                    sx={{
                      borderBottom: taxTotals.length !== 0 ? 'none' : theme => `1px solid ${theme.palette.divider}`
                    }}
                  >
                    <Typography variant='caption'>{currencyFormatter.format(debitSubTotal)}</Typography>
                  </TableCell>
                  <TableCell
                    align='right'
                    sx={{
                      borderBottom: taxTotals.length !== 0 ? 'none' : theme => `1px solid ${theme.palette.divider}`
                    }}
                  >
                    <Typography variant='caption'>{currencyFormatter.format(creditSubTotal)}</Typography>
                  </TableCell>
                  <TableCell
                    sx={{
                      borderBottom: taxTotals.length !== 0 ? 'none' : theme => `1px solid ${theme.palette.divider}`
                    }}
                  />
                </TableRow>

                {/* Tax Rows */}
                {taxTotals.length !== 0 &&
                  taxTotals.map((currentTax, index) => (
                    <TableRow key={currentTax.id}>
                      <TableCell
                        colSpan={3}
                        align='right'
                        sx={{
                          fontWeight: 'bold',
                          borderBottom:
                            index + 1 !== taxTotals.length ? 'none' : theme => `1px solid ${theme.palette.divider}`
                        }}
                      >
                        <Typography variant='caption'>{`${currentTax.name} ( ${currentTax.rate}% )`}</Typography>
                      </TableCell>
                      <TableCell
                        align='right'
                        sx={{
                          borderBottom:
                            index + 1 !== taxTotals.length ? 'none' : theme => `1px solid ${theme.palette.divider}`
                        }}
                      >
                        <Typography variant='caption'>{currencyFormatter.format(currentTax.debit)}</Typography>
                      </TableCell>
                      <TableCell
                        align='right'
                        sx={{
                          borderBottom:
                            index + 1 !== taxTotals.length ? 'none' : theme => `1px solid ${theme.palette.divider}`
                        }}
                      >
                        <Typography variant='caption'>{currencyFormatter.format(currentTax.credit)}</Typography>
                      </TableCell>
                      <TableCell
                        sx={{
                          borderBottom:
                            index + 1 !== taxTotals.length ? 'none' : theme => `1px solid ${theme.palette.divider}`
                        }}
                      />
                    </TableRow>
                  ))}

                {/* Total Row */}
                <TableRow>
                  <TableCell colSpan={3} align='right' sx={{ fontWeight: 'bold' }}>
                    <Typography variant='caption'>
                      TOTAL
                      {balanceDifference > 0 && (
                        <>
                          <br />{' '}
                          <Typography variant='caption' color='error.main' role='status'>
                            Out of balance by: {currencyFormatter.format(balanceDifference)}
                          </Typography>
                        </>
                      )}
                    </Typography>
                  </TableCell>
                  <TableCell align='right' sx={{ fontWeight: 'bold' }}>
                    <Typography variant='caption'>{currencyFormatter.format(debitTotalWithTax)}</Typography>
                  </TableCell>
                  <TableCell align='right' sx={{ fontWeight: 'bold' }}>
                    <Typography variant='caption'>{currencyFormatter.format(creditTotalWithTax)}</Typography>
                  </TableCell>
                  <TableCell />
                </TableRow>
              </TableFooter>
            </Table>
          </Paper>

          {(validationError || error) && <Alert severity='error'>{validationError || error}</Alert>}
          {issue && <Alert severity='info'>{issue}</Alert>}
          <Stack gap={2} direction='row' alignItems='center' flexWrap='wrap'>
            {rights.post && (
              <Button variant='contained' disabled={disabled} onClick={() => submit('posted')}>
                Post Entry
              </Button>
            )}
            <Button color='secondary' variant='outlined' disabled={disabled} onClick={() => submit('draft')}>
              Save as Draft
            </Button>

            <Button
              color={isDirty ? 'error' : 'secondary'}
              disabled={locked}
              onClick={() => {
                if (isDirty) setIsCancelModalOpen(true)
                else {
                  setIsDiscarding(true)
                  onClose()
                }
              }}
            >
              {isDirty ? 'Discard' : 'Cancel'}
            </Button>
          </Stack>
        </Stack>
      </Stack>

      {/* Cancel Confirmation Modal */}
      <CustomModal
        closeAfterTransition={true}
        open={isCancelModalOpen}
        onClose={() => setIsCancelModalOpen(false)}
        title='Discard Changes'
        description='Are you sure you want to discard your changes?'
        actions={
          <>
            <Button
              color='secondary'
              variant='outlined'
              disabled={isDiscarding}
              onClick={() => setIsCancelModalOpen(false)}
            >
              Keep editing
            </Button>
            <Button
              color='error'
              variant='contained'
              disabled={isDiscarding}
              onClick={() => {
                setIsDiscarding(true)
                onClose()
              }}
            >
              Discard
            </Button>
          </>
        }
      />
    </>
  )
}

export default CreateJournalEntryForm
