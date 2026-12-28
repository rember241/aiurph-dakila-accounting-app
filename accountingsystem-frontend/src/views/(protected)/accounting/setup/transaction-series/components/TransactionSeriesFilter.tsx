'use client'

import { FormControl, InputLabel, MenuItem, Select } from '@mui/material'

import type { JournalNumberResetInterval } from '@/features/(protected)/accounting/setup/transaction-series/model/transaction-series.types'

type Props = {
  value: JournalNumberResetInterval | ''
  setResetInterval: (value: JournalNumberResetInterval | '') => void
  disabled: boolean
}

// Dropdown options for journal number reset intervals
const resetIntervals = [
  {
    label: 'All Intervals',
    value: ''
  },
  {
    label: 'Daily',
    value: 'daily'
  },
  {
    label: 'Weekly',
    value: 'weekly'
  },
  {
    label: 'Monthly',
    value: 'monthly'
  },
  {
    label: 'Yearly',
    value: 'yearly'
  }
]

function TransactionSeriesFilter({ value, setResetInterval, disabled }: Props) {
  return (
    <FormControl fullWidth size='small' disabled={disabled}>
      <InputLabel id='reset-interval-label'>Reset Interval</InputLabel>
      <Select
        label='Reset Interval'
        value={value}
        id='reset-interval'
        labelId='reset-interval-label'
        onChange={event => setResetInterval(event.target.value as JournalNumberResetInterval | '')}
      >
        {resetIntervals.map(interval => (
          <MenuItem key={interval.value} value={interval.value}>
            {interval.label}
          </MenuItem>
        ))}
      </Select>
    </FormControl>
  )
}

export default TransactionSeriesFilter
