import type { ComponentProps, ReactNode } from 'react'

import Button from '@mui/material/Button'
import Paper from '@mui/material/Paper'
import Stack from '@mui/material/Stack'

import FilterSearchField from './FilterSearchField'
import FilterTabs from './Accounting/FilterTabs'

export const FILTER_MENU_PROPS = { sx: { '& .MuiMenuItem-root': { minHeight: 44 } } }

type StatusFiltersProps<Value extends string> = ComponentProps<typeof FilterTabs<Value>> & {
  search: Pick<ComponentProps<typeof FilterSearchField>, 'label' | 'placeholder' | 'value' | 'onChange'>
  onReset?: () => void
  action?: ReactNode
  children?: ReactNode
  mb?: number
}

export default function StatusFilters<Value extends string>({
  search,
  onReset,
  action,
  children,
  mb,
  ...tabs
}: StatusFiltersProps<Value>) {
  return (
    <Paper
      sx={{
        minWidth: 0,
        pt: 1,
        mb,
        '& .MuiButton-root, & .MuiInputBase-root': { minHeight: 44 },
        '& .MuiSelect-select': { py: 2.75 }
      }}
    >
      <FilterTabs {...tabs} />
      <Stack
        direction='row'
        useFlexGap
        flexWrap='wrap'
        spacing={2}
        sx={{
          p: 3,
          '& > .MuiFormControl-root': { flex: '1 1 11rem' },
          '& > .MuiTextField-root': { flex: '2 1 18rem' }
        }}
      >
        <FilterSearchField {...search} disabled={tabs.disabled} />
        {children}
        {onReset || action ? (
          <Stack direction='row' useFlexGap flexWrap='wrap' spacing={1.5} justifyContent='flex-end' sx={{ ml: 'auto' }}>
            {onReset ? (
              <Button
                variant='text'
                color='secondary'
                disabled={tabs.disabled}
                onClick={onReset}
                startIcon={<i className='bx-reset' aria-hidden='true' />}
              >
                Clear filters
              </Button>
            ) : null}
            {action}
          </Stack>
        ) : null}
      </Stack>
    </Paper>
  )
}
