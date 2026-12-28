// Props for this functional component
import { Button, Dialog, DialogActions, DialogContent, DialogContentText, DialogTitle } from '@mui/material'

import type { JournalNumberColumn } from '@/features/(protected)/accounting/setup/transaction-series/model/transaction-series.types'

interface ModalProps {
  open: boolean
  onClose: () => void
  journalNumber: JournalNumberColumn | null
  isDeleting: boolean
  onCancel: () => void
  onDelete: () => void
}

function DeleteConfirmationModal({ open, onClose, journalNumber, isDeleting, onCancel, onDelete }: ModalProps) {
  return (
    <Dialog disableEscapeKeyDown open={open} onClose={onClose}>
      <DialogTitle>Confirm Delete</DialogTitle>
      <DialogContent>
        <DialogContentText>
          {journalNumber?.isUsed ? (
            'This series has been used. Set it to inactive instead of deleting it.'
          ) : (
            `Permanently delete the unused series "${journalNumber?.name}"?`
          )}
        </DialogContentText>
      </DialogContent>
      <DialogActions>
        <Button color='secondary' key='cancel-delete' disabled={isDeleting} onClick={onCancel}>
          Cancel
        </Button>
        <Button color='error' variant='contained' key='confirm-delete' onClick={onDelete} disabled={isDeleting || !!journalNumber?.isUsed}>
          Delete
        </Button>
      </DialogActions>
    </Dialog>
  )
}

export default DeleteConfirmationModal
