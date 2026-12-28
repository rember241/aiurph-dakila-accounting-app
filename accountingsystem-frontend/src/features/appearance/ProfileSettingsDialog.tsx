'use client'

import { useEffect, useRef, useState } from 'react'

import Alert from '@mui/material/Alert'
import Button from '@mui/material/Button'
import Dialog from '@mui/material/Dialog'
import DialogActions from '@mui/material/DialogActions'
import DialogContent from '@mui/material/DialogContent'
import DialogTitle from '@mui/material/DialogTitle'
import FormControlLabel from '@mui/material/FormControlLabel'
import Radio from '@mui/material/Radio'
import RadioGroup from '@mui/material/RadioGroup'
import Typography from '@mui/material/Typography'

import type { Mode } from '@core/types'
import { appearanceOptions } from './appearance'
import { useAppearance } from './AppearanceProvider'

type Props = {
  open: boolean
  name: string
  email: string
  onClose: () => void
  onExited: () => void
}

export function AppearanceChoices({ value, disabled, onChange }: {
  value: Mode
  disabled: boolean
  onChange: (mode: Mode) => void
}) {
  return (
    <>
      <Typography component='h3' variant='h6' id='appearance-label' sx={{ mt: 5 }}>
        Appearance
      </Typography>
      <Typography variant='body2' color='text.secondary' id='appearance-help' sx={{ mb: 2 }}>
        System follows your device’s light or dark setting.
      </Typography>
      <RadioGroup aria-labelledby='appearance-label' aria-describedby='appearance-help' name='appearance' value={value}>
        {appearanceOptions.map(option => (
          <FormControlLabel
            key={option.mode}
            value={option.mode}
            label={option.label}
            disabled={disabled}
            control={<Radio color='default' onChange={() => onChange(option.mode)} />}
            sx={{
              minHeight: 44,
              mx: 0,
              '& .MuiRadio-root:not(.Mui-checked) svg path': { stroke: 'var(--mui-palette-text-secondary)' },
              '& .MuiRadio-root.Mui-checked': { color: 'text.primary' },
              '& .MuiRadio-root.Mui-focusVisible': { outline: '2px solid var(--mui-palette-text-primary)' }
            }}
          />
        ))}
      </RadioGroup>
    </>
  )
}

export function ProfileSettingsDialog({ open, name, email, onClose, onExited }: Props) {
  const { mode, save, saving } = useAppearance()
  const [draft, setDraft] = useState<Mode | null>(null)
  const [error, setError] = useState<{ message: string } | null>(null)
  const errorRef = useRef<HTMLDivElement>(null)

  useEffect(() => {
    if (!open || !error) return
    errorRef.current?.focus({ preventScroll: true })
    errorRef.current?.scrollIntoView({ block: 'nearest' })
  }, [open, error])

  async function submit() {
    if (!draft || saving) return
    setError(null)
    const message = await save(draft)

    if (message) setError({ message })
    else onClose()
  }

  return (
    <Dialog
      open={open}
      fullWidth
      maxWidth='xs'
      sx={{ '@media print': { display: 'none !important' } }}
      aria-labelledby='profile-settings-title'
      onClose={() => !saving && onClose()}
      disableRestoreFocus
      slotProps={{
        transition: {
          onExited: () => {
            setDraft(null)
            setError(null)
            onExited()
          }
        }
      }}
    >
      <DialogTitle id='profile-settings-title'>Profile settings</DialogTitle>
      <DialogContent sx={{ overflowWrap: 'anywhere' }}>
        <Typography fontWeight={600}>{name}</Typography>
        <Typography variant='body2' color='text.secondary'>{email}</Typography>
        <AppearanceChoices
          value={draft ?? mode}
          disabled={saving}
          onChange={next => {
            setDraft(next)
            setError(null)
          }}
        />
        {error && (
          <Alert
            ref={errorRef}
            role='alert'
            tabIndex={-1}
            severity='error'
            sx={{ mt: 3, color: 'text.primary', '&:focus': { outline: '2px solid currentColor' } }}
          >
            {error.message}
          </Alert>
        )}
        {saving && <Typography role='status' variant='body2'>Saving appearance…</Typography>}
      </DialogContent>
      <DialogActions sx={{
        '& .MuiButton-root': { minHeight: 44 },
        '& .Mui-focusVisible': { outline: '2px solid var(--mui-palette-text-primary)', outlineOffset: 2 }
      }}>
        <Button color='inherit' onClick={onClose} disabled={saving}>Cancel</Button>
        <Button variant='contained' disabled={saving || !draft || draft === mode} onClick={submit}>
          Save changes
        </Button>
      </DialogActions>
    </Dialog>
  )
}
