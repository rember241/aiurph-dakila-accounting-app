import { useId } from 'react'

import Box from '@mui/material/Box'
import Stack from '@mui/material/Stack'

type FilterOption<Value extends string> = { value: Value; label: string; icon: string }

type FilterTabsProps<Value extends string> = {
  label: string
  value: Value
  onChange: (value: Value) => void
  options: readonly FilterOption<Value>[]
  disabled?: boolean
}

export const ACTIVE_STATUS_FILTERS = [
  { value: '', label: 'All Statuses', icon: 'bx-list-ul' },
  { value: 'active', label: 'Active', icon: 'bx-check-circle' },
  { value: 'inactive', label: 'Inactive', icon: 'bx-minus-circle' }
] as const

export default function FilterTabs<Value extends string>({
  label,
  value,
  onChange,
  options,
  disabled
}: FilterTabsProps<Value>) {
  const name = useId()

  return (
    <Stack
      role='radiogroup'
      aria-label={label}
      direction='row'
      flexWrap='wrap'
      sx={{ px: { xs: 1, sm: 3 }, borderBottom: 1, borderColor: 'divider' }}
    >
      {options.map(option => (
        <Box
          key={option.value}
          component='label'
          sx={{
            position: 'relative',
            display: 'inline-flex',
            alignItems: 'center',
            justifyContent: 'center',
            gap: 1.5,
            minWidth: 44,
            minHeight: 44,
            px: { xs: 2, sm: 3 },
            typography: 'body2',
            color: value === option.value ? 'var(--primary-action-color)' : 'text.secondary',
            fontWeight: value === option.value ? 700 : 500,
            borderBottom: '2px solid',
            borderColor: value === option.value ? 'currentColor' : 'transparent',
            opacity: disabled ? 0.6 : 1,
            '&:hover': { bgcolor: disabled ? undefined : 'action.hover' },
            '&:focus-within': { outline: '2px solid var(--primary-action-color)', outlineOffset: -2 }
          }}
        >
          <Box
            component='input'
            type='radio'
            name={name}
            checked={value === option.value}
            value={option.value}
            disabled={disabled}
            onChange={() => onChange(option.value)}
            sx={{
              position: 'absolute',
              inset: 0,
              m: 0,
              width: '100%',
              height: '100%',
              opacity: 0,
              cursor: disabled ? 'default' : 'pointer'
            }}
          />
          <Box component='i' className={option.icon} aria-hidden sx={{ display: { xs: 'none', sm: 'inline-block' } }} />
          {option.label}
        </Box>
      ))}
    </Stack>
  )
}
