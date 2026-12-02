import InputAdornment from '@mui/material/InputAdornment'
import TextField from '@mui/material/TextField'
import type { SxProps, Theme } from '@mui/material/styles'

type FilterSearchFieldProps = {
  label: string
  placeholder: string
  value: string
  onChange: (value: string) => void
  disabled?: boolean
  sx?: SxProps<Theme>
}

export default function FilterSearchField({
  label,
  placeholder,
  value,
  onChange,
  disabled,
  sx
}: FilterSearchFieldProps) {
  return (
    <TextField
      fullWidth
      size='small'
      type='search'
      value={value}
      placeholder={placeholder}
      disabled={disabled}
      onChange={event => onChange(event.target.value)}
      slotProps={{
        htmlInput: { 'aria-label': label },
        input: {
          startAdornment: (
            <InputAdornment position='start' sx={{ color: 'text.secondary' }}>
              <i className='bx-search' aria-hidden='true' />
            </InputAdornment>
          ),
          sx: {
            bgcolor: 'action.hover',
            '&.Mui-focused': {
              bgcolor: 'background.paper',
              '& .MuiInputAdornment-root': { color: 'primary.main' }
            }
          }
        }
      }}
      sx={[{ minWidth: 0 }, ...(Array.isArray(sx) ? sx : sx ? [sx] : [])]}
    />
  )
}
