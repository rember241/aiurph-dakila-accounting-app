import Button from '@mui/material/Button'

import { FormControl, InputLabel, Select } from '@mui/material'

import MenuItem from '@mui/material/MenuItem'

import StatusFilters, { FILTER_MENU_PROPS } from '@components/app/StatusFilters'

import type {
  FiscalYear,
  FiscalYearStatus,
  PeriodStatus
} from '@/features/(protected)/accounting/setup/period-management/models/period-management.types'

const allStatuses = { value: '', label: 'All Statuses', icon: 'bx-list-ul' } as const
const openStatus = { value: 'open', label: 'Open', icon: 'bx-lock-open-alt' } as const
const closedStatus = { value: 'closed', label: 'Closed', icon: 'bx-lock-alt' } as const
const fiscalYearStatuses = [allStatuses, openStatus, closedStatus]

const periodStatuses = [
  allStatuses,
  openStatus,
  { value: 'soft_closed', label: 'Soft Closed', icon: 'bx-time-five' },
  closedStatus
] as const

type FiscalYearsFilterProps = {
  viewMode: 'period' | 'fiscal_year'

  searchValue: string
  onSearchChange: (value: string) => void

  fiscalStatusTypeValue: FiscalYearStatus | ''
  onFiscalStatusTypeChange: (value: FiscalYearStatus | '') => void

  periodStatusTypeValue: PeriodStatus | ''
  onPeriodStatusTypeChange: (value: PeriodStatus | '') => void

  selectedFiscalYearId: string
  onFiscalYearChange: (value: string) => void
  fiscalYearOptions: FiscalYear[]

  onClick?: () => void
  canCreateFiscalYear?: boolean
}

function AccountingPeriodTableActions({
  viewMode,
  searchValue,
  onSearchChange,
  fiscalStatusTypeValue,
  onFiscalStatusTypeChange,
  periodStatusTypeValue,
  onPeriodStatusTypeChange,
  selectedFiscalYearId,
  onFiscalYearChange,
  fiscalYearOptions,
  onClick = () => {},
  canCreateFiscalYear = true
}: FiscalYearsFilterProps) {
  if (viewMode === 'fiscal_year') {
    return (
      <StatusFilters
        mb={3}
        label='Fiscal year status'
        value={fiscalStatusTypeValue}
        onChange={onFiscalStatusTypeChange}
        options={fiscalYearStatuses}
        search={{
          label: 'Search fiscal years',
          placeholder: 'Fiscal year code or name',
          value: searchValue,
          onChange: onSearchChange
        }}
        onReset={
          searchValue || fiscalStatusTypeValue
            ? () => {
                onSearchChange('')
                onFiscalStatusTypeChange('')
              }
            : undefined
        }
        action={
          canCreateFiscalYear && (
            <Button variant='contained' onClick={onClick} startIcon={<i className='bx-plus' aria-hidden />}>
              New Fiscal Year
            </Button>
          )
        }
      />
    )
  }

  return (
    <StatusFilters
      mb={3}
      label='Period status'
      value={periodStatusTypeValue}
      onChange={onPeriodStatusTypeChange}
      options={periodStatuses}
      search={{
        label: 'Search periods',
        placeholder: 'Period, number or fiscal year',
        value: searchValue,
        onChange: onSearchChange
      }}
      onReset={
        searchValue || periodStatusTypeValue
          ? () => {
              onSearchChange('')
              onPeriodStatusTypeChange('')
            }
          : undefined
      }
    >
      <FormControl sx={{ minWidth: { md: 260 } }} size='small'>
        <InputLabel id='period-year-label'>Fiscal Year</InputLabel>
        <Select
          MenuProps={FILTER_MENU_PROPS}
          label='Fiscal Year'
          labelId='period-year-label'
          value={selectedFiscalYearId}
          disabled={fiscalYearOptions.length === 0}
          onChange={e => onFiscalYearChange(e.target.value)}
        >
          {fiscalYearOptions.map(fiscalYear => (
            <MenuItem key={fiscalYear.id} value={fiscalYear.id}>
              {fiscalYear.code} — {fiscalYear.name}
              {fiscalYear.is_current ? ' (Current)' : ''}
            </MenuItem>
          ))}
        </Select>
      </FormControl>
    </StatusFilters>
  )
}

export default AccountingPeriodTableActions
