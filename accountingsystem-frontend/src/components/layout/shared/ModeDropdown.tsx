'use client'

import { useRef, useState } from 'react'

import Alert from '@mui/material/Alert'
import IconButton from '@mui/material/IconButton'
import Menu from '@mui/material/Menu'
import MenuItem from '@mui/material/MenuItem'
import Snackbar from '@mui/material/Snackbar'
import Tooltip from '@mui/material/Tooltip'

import { appearanceOptions } from '@/features/appearance/appearance'
import { useAppearance } from '@/features/appearance/AppearanceProvider'

export default function ModeDropdown() {
  const { mode, save, saving } = useAppearance()
  const [open, setOpen] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const anchor = useRef<HTMLButtonElement>(null)
  const current = appearanceOptions.find(option => option.mode === mode)!
  const label = saving ? 'Saving appearance…' : `Appearance: ${current.label}`

  return (
    <>
      <Tooltip title={label}>
        <IconButton
          ref={anchor}
          aria-label={label}
          aria-haspopup='menu'
          aria-expanded={open}
          aria-disabled={saving}
          onClick={() => !saving && setOpen(true)}
          sx={{
            color: 'text.primary', width: 44, height: 44, opacity: saving ? 0.6 : 1,
            '&.Mui-focusVisible': { outline: '2px solid currentColor' }
          }}
        >
          <i aria-hidden className={current.icon} />
        </IconButton>
      </Tooltip>
      <Menu
        open={open}
        anchorEl={anchor.current}
        anchorOrigin={{ vertical: 'bottom', horizontal: 'right' }}
        transformOrigin={{ vertical: 'top', horizontal: 'right' }}
        onClose={() => setOpen(false)}
        slotProps={{ list: { 'aria-label': 'Appearance' }, paper: { sx: { minWidth: 170 } } }}
      >
        {appearanceOptions.map(option => (
          <MenuItem
            key={option.mode}
            role='menuitemradio'
            aria-checked={mode === option.mode}
            selected={mode === option.mode}
            sx={{
              minHeight: 44,
              '&.Mui-selected': { color: 'text.primary' },
              '&.Mui-focusVisible': { outline: '2px solid currentColor', outlineOffset: -2 }
            }}
            onClick={async () => {
              setOpen(false)
              setError(null)
              setError(await save(option.mode))
            }}
          >
            <i aria-hidden className={option.icon} />
            {option.label}
            {mode === option.mode && <i aria-hidden className='bx-check mis-auto' />}
          </MenuItem>
        ))}
      </Menu>
      <Snackbar open={!!error} onClose={(_, reason) => reason !== 'clickaway' && setError(null)}>
        <Alert severity='error' onClose={() => setError(null)}>{error}</Alert>
      </Snackbar>
    </>
  )
}
