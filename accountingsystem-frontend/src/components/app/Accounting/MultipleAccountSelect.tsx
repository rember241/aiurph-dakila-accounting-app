import {
  Autocomplete,
  Checkbox,
  Chip,
  darken,
  FormControlLabel,
  lighten,
  Stack,
  styled,
  TextField
} from '@mui/material'

import type { AccountGroup } from '@/features/(protected)/accounting/setup/chart-of-accounts/model/accounts.types'

// Props for this functional component
interface SelectProps {
  disabled: boolean
  accounts: AccountGroup[]
  selectedAccounts: string[]
  setSelectedAccounts: (accountIds: string[]) => void
}

// Keep group components mounted while toggling individual accounts.
const GroupHeader = styled('div')(({ theme }) => ({
  position: 'sticky',
  top: '-8px',
  padding: '5px 10px',
  color: theme.palette.text.primary,
  zIndex: 1,
  backgroundColor: lighten(theme.palette.primary.light, 0.85),
  ...theme.applyStyles('dark', {
    backgroundColor: darken(theme.palette.primary.dark, 0)
  })
}))

// Menu item style for the grouped account options
const GroupItems = styled('ul')({
  padding: 0
})

function MultipleAccountSelect({ disabled, accounts, selectedAccounts, setSelectedAccounts }: SelectProps) {
  const selection = new Set(selectedAccounts)
  const selected = accounts.filter(account => selection.has(account.id))
  const all = accounts.length > 0 && selected.length === accounts.length
  const partial = !all && selected.length > 0

  return (
    <Stack sx={{ width: '100%' }} gap={1}>
      <Autocomplete
        multiple
        openOnFocus
        limitTags={2}
        fullWidth
        options={accounts}
        disabled={disabled}
        disableCloseOnSelect
        groupBy={account => account.coreType}
        value={selected}
        onChange={(_, account) => {
          setSelectedAccounts(account.map(account => account.id))
        }}
        getOptionLabel={account => `(${account.code}) ${account.name}`}
        renderInput={params => (
          <TextField
            {...params}
            label='Selected accounts'
            placeholder={selectedAccounts.length === 0 ? 'Select account' : ''}
          />
        )}
        renderGroup={params => (
          <li key={params.key}>
            <GroupHeader>{params.group}</GroupHeader>
            <GroupItems>{params.children}</GroupItems>
          </li>
        )}
        renderOption={(props, option, { selected }) => {
          const { key, ...optionProps } = props

          return (
            <li key={key} {...optionProps}>
              <Checkbox checked={selected} tabIndex={-1} aria-hidden sx={{ mr: 2, pointerEvents: 'none' }} />
              {`(${option.code}) ${option.name}`}
            </li>
          )
        }}
        renderValue={(value, getTagProps) => {
          const visible = value.slice(0, 2)
          const hiddenCount = value.length - visible.length

          return (
            <>
              {visible.map((account, index) => {
                const { key, ...tagProps } = getTagProps({ index })

                return <Chip key={key} {...tagProps} label={account.name} />
              })}

              {hiddenCount > 0 && <Chip label={`+${hiddenCount}`} />}
            </>
          )
        }}
      />
      <FormControlLabel
        sx={{ alignSelf: 'flex-start', minHeight: 44, mr: 0 }}
        label={`Select all accounts (${selected.length}/${accounts.length})`}
        control={
          <Checkbox
            disabled={disabled || !accounts.length}
            checked={all}
            indeterminate={partial}
            slotProps={{ input: { 'aria-label': 'Select all accounts', 'aria-checked': partial ? 'mixed' : all } }}
            sx={{ width: 44, height: 44 }}
            onChange={(_, checked) => setSelectedAccounts(checked ? accounts.map(account => account.id) : [])}
          />
        }
      />
    </Stack>
  )
}

export default MultipleAccountSelect
