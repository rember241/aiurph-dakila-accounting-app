import { Button, Dialog, DialogActions, DialogContent, DialogContentText, DialogTitle } from '@mui/material'

// Props for this functional component
interface ModalProps {
  open: boolean
  onClose: () => void
  onCancel: () => void
  onConfirm: () => void
}

function EditConfirmationModal({ open, onClose, onCancel, onConfirm }: ModalProps) {
  return (
    <Dialog disableEscapeKeyDown open={open} onClose={onClose}>
      <DialogTitle>Confirm Update</DialogTitle>
      <DialogContent>
        <DialogContentText>
          <span style={{ fontWeight: 'bold', textDecoration: 'underline' }}>
            This journal number has been used in previous transactions.
          </span>{' '}
          Saving these changes keeps the prefix, next number and existing journal entries unchanged.
        </DialogContentText>
      </DialogContent>
      <DialogActions>
        <Button key='cancel-edit' color='secondary' onClick={onCancel}>
          Cancel
        </Button>
        <Button key='confirm-edit' variant='contained' onClick={onConfirm}>
          Confirm
        </Button>
      </DialogActions>
    </Dialog>
  )
}

export default EditConfirmationModal
