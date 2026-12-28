import { useEffect, useRef, useState, type ReactNode } from 'react'

import { Alert, Button, Dialog, DialogActions, DialogContent, DialogTitle } from '@mui/material'

import { journalError } from '../../components/JournalEditor'

type Props = {
  title: string
  open: boolean
  dirty: boolean
  submitting: boolean
  close: () => void
  reset: () => void
  submit: () => Promise<void>
  children: ReactNode
}

export function QuickSetupDialog({ title, open, dirty, submitting, close, reset, submit, children }: Props) {
  const [confirm, setConfirm] = useState(false)
  const [error, setError] = useState('')
  const lock = useRef(false)

  useEffect(() => {
    if (!open) {
      setError('')
      setConfirm(false)
      reset()
    }
  }, [open, reset])

  function requestClose() {
    if (submitting || lock.current) return
    if (dirty) setConfirm(true)
    else close()
  }

  async function save() {
    if (lock.current || submitting || confirm) return
    lock.current = true
    setError('')

    try {
      await submit()
    } catch (reason) {
      setError(journalError(reason))
    } finally {
      lock.current = false
    }
  }

  return (
    <Dialog fullWidth maxWidth='sm' open={open} onClose={requestClose}>
      <DialogTitle>{title}</DialogTitle>
      <DialogContent>
        {error && (
          <Alert severity='error' sx={{ mb: 3 }}>
            {error}
          </Alert>
        )}
        {children}
      </DialogContent>
      <DialogActions>
        <Button color={dirty ? 'error' : 'secondary'} disabled={submitting} onClick={requestClose}>
          {dirty ? 'Discard' : 'Close'}
        </Button>
        <Button variant='contained' disabled={submitting} onClick={save}>
          {submitting ? 'Adding…' : 'Add'}
        </Button>
      </DialogActions>
      <Dialog open={confirm} onClose={() => setConfirm(false)}>
        <DialogTitle>Discard changes?</DialogTitle>
        <DialogActions>
          <Button onClick={() => setConfirm(false)}>Keep editing</Button>
          <Button color='error' disabled={submitting} onClick={close}>
            Discard
          </Button>
        </DialogActions>
      </Dialog>
    </Dialog>
  )
}
