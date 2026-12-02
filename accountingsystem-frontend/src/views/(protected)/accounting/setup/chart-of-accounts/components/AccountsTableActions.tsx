import React from 'react'

import Paper from '@mui/material/Paper'

import Button from '@mui/material/Button'

import { FormControl, InputLabel, Select, Stack } from '@mui/material'

import MenuItem from '@mui/material/MenuItem'

import FilterSearchField from '@components/app/FilterSearchField'
import FilterTabs from '@components/app/FilterTabs'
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

  return (
    <Paper sx={{ mb: 3, pt: 2 }}>
      <FilterTabs label='Filter accounts' value={accountFilter} onChange={onAccountFilterChange} options={ACCOUNT_FILTERS} />
      <Stack
        direction={{ xs: 'column', md: 'row' }}
        justifyContent='space-between'
        alignItems={{ xs: 'stretch', md: 'center' }}
        gap={3}
        sx={{ p: { xs: 3, sm: 5 } }}
      >
        <FilterSearchField
          label='Search accounts'
          placeholder='Search accounts'
          value={searchValue}
          onChange={onSearchChange}
          sx={{ maxWidth: { md: 360 } }}
        />

        <Stack direction='row' alignItems='center' flexWrap='wrap' gap={2} sx={{ flexShrink: 0 }}>
          {/* Status */}
          <FormControl sx={{ minWidth: 120 }} size='small'>
            <InputLabel id='status-label'>Status</InputLabel>
            <Select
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

          {/* Create Button */}
          {canCreateAccount ? (
            <Button variant={'contained'} size={'medium'} onClick={onClick} startIcon={<i className={'bx-plus'} />}>
              New Account
            </Button>
          ) : null}
        </Stack>
      </Stack>
    </Paper>
  )
}

export default AccountsTableActions
