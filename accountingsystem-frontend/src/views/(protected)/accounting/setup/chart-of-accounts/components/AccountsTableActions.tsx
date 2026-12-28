import Button from '@mui/material/Button'

import { FormControl, InputLabel, Select } from '@mui/material'

import MenuItem from '@mui/material/MenuItem'

import StatusFilters, { FILTER_MENU_PROPS } from '@components/app/StatusFilters'
import { ACCOUNT_FILTERS } from '@/features/(protected)/accounting/setup/chart-of-accounts/model/accounts.types'

import type {
  AccountStatus,
  AccountFilter,
  AccountPosting
} from '@/features/(protected)/accounting/setup/chart-of-accounts/model/accounts.types'

type AccountsFilterProps = {
  searchValue: string
  onSearchChange: (value: string) => void

  accountFilter: AccountFilter
  onAccountFilterChange: (value: AccountFilter) => void

  statusValue: AccountStatus | ''
  onStatusChange: (value: AccountStatus | '') => void

  postingValue: AccountPosting
  onPostingChange: (value: AccountPosting) => void

  onClick: () => void
  canCreateAccount?: boolean
}

function AccountsTableActions({
  searchValue,
  onSearchChange,
  accountFilter,
  onAccountFilterChange,
  statusValue,
  onStatusChange,
  postingValue,
  onPostingChange,
  onClick,
  canCreateAccount = true
}: AccountsFilterProps) {
  type PostingSelectValue = '' | 'true' | 'false'

  const toPostingSelectValue = (v: AccountPosting | undefined): PostingSelectValue => {
    if (v === true) return 'true'
    if (v === false) return 'false'

    return ''
  }

  function clearFilters() {
    onSearchChange('')
    onAccountFilterChange('')
    onStatusChange('')
    onPostingChange(undefined)
  }

  return (
    <StatusFilters
      mb={3}
      label='Filter accounts'
      value={accountFilter}
      onChange={onAccountFilterChange}
      options={ACCOUNT_FILTERS}
      search={{
        label: 'Search accounts',
        placeholder: 'Search accounts',
        value: searchValue,
        onChange: onSearchChange
      }}
      onReset={searchValue || accountFilter || statusValue || postingValue !== undefined ? clearFilters : undefined}
      action={
        canCreateAccount && (
          <Button variant='contained' onClick={onClick} startIcon={<i className='bx-plus' aria-hidden />}>
            New Account
          </Button>
        )
      }
    >
      {/* Status */}
      <FormControl sx={{ minWidth: 120 }} size='small'>
        <InputLabel id='status-label'>Status</InputLabel>
        <Select
          MenuProps={FILTER_MENU_PROPS}
          labelId='status-label'
          value={statusValue}
          label='Status'
          onChange={e => onStatusChange(e.target.value as AccountStatus | '')}
        >
          <MenuItem value=''>All</MenuItem>
          <MenuItem value='active'>Active</MenuItem>
          <MenuItem value='inactive'>Inactive</MenuItem>
        </Select>
      </FormControl>

      {/* Posting */}
      <FormControl sx={{ minWidth: 140 }} size='small'>
        <InputLabel id='posting-label'>Posting</InputLabel>
        <Select
          MenuProps={FILTER_MENU_PROPS}
          labelId='posting-label'
          label='Posting'
          value={toPostingSelectValue(postingValue)}
          onChange={e => {
            const v = e.target.value as PostingSelectValue

            onPostingChange(v === '' ? undefined : v === 'true')
          }}
        >
          <MenuItem value=''>All</MenuItem>
          <MenuItem value='true'>Posting</MenuItem>
          <MenuItem value='false'>Non-posting</MenuItem>
        </Select>
      </FormControl>
    </StatusFilters>
  )
}

export default AccountsTableActions
