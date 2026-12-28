import { useState } from 'react'

import { Alert, Button, MenuItem, Stack, Typography } from '@mui/material'

import CustomTextField from '@core/components/mui/TextField'
import { transitionPeriodStatusSchema } from '@/features/(protected)/accounting/setup/period-management/models/period-management.schema'
import type {
  AccountingPeriod,
  PeriodStatus,
  TransitionPeriodStatusPayload
} from '@/features/(protected)/accounting/setup/period-management/models/period-management.types'

type Props = {
  period: AccountingPeriod
  busy: boolean
  close: () => void
  save: (payload: TransitionPeriodStatusPayload) => void
}

export default function AccountingPeriodSettingsForm({ period, busy, close, save }: Props) {
  const [status, setStatus] = useState(period.status)
  const [reason, setReason] = useState('')
  const editable = period.status !== 'closed' && period.fiscal_year?.status === 'open' && period.fiscal_year.is_current
  const payload = transitionPeriodStatusSchema.safeParse({ status, reason })
  const changed = editable && status !== period.status

  return (
    <Stack
      spacing={4}
      component='form'
      onSubmit={event => {
        event.preventDefault()
        if (changed && payload.success && !busy) save(payload.data)
      }}
    >
      <Typography>
        {period.fiscal_year?.code} · {period.name} ({period.start_date.slice(0, 10)} – {period.end_date.slice(0, 10)})
      </Typography>
      <CustomTextField
        select
        label='Period status'
        disabled={busy || !editable}
        value={status}
        onChange={e => setStatus(e.target.value as PeriodStatus)}
      >
        <MenuItem value='open'>Open</MenuItem>
        <MenuItem value='soft_closed'>Soft closed</MenuItem>
        <MenuItem value='closed'>Final closed</MenuItem>
      </CustomTextField>
      {status === 'closed' ? (
        <Alert severity='warning'>
          Final closure permanently blocks posting. This period cannot be reopened. The last final close also closes its
          fiscal year. Before closing the last period, post closing journals for each fund with outstanding net earnings.
        </Alert>
      ) : !editable ? (
        <Alert severity='info'>Only periods in the current open fiscal year can be edited here.</Alert>
      ) : (
        <Alert severity='info'>
          {status === 'soft_closed'
            ? 'Soft close still allows general ledger adjustments. Use final closure to block posting permanently.'
            : 'Opening removes period locks.'}
        </Alert>
      )}
      {changed && (
        <CustomTextField
          label='Reason'
          multiline
          required
          disabled={busy}
          value={reason}
          onChange={e => setReason(e.target.value)}
          slotProps={{ htmlInput: { maxLength: 500 } }}
          helperText={`${reason.length}/500`}
        />
      )}
      <Stack direction='row' gap={2} justifyContent='flex-end' flexWrap='wrap'>
        <Button onClick={close} disabled={busy}>
          {editable ? 'Cancel' : 'Close'}
        </Button>
        {editable && (
          <Button
            variant='contained'
            color={status === 'closed' ? 'error' : 'primary'}
            type='submit'
            disabled={busy || !changed || !payload.success}
          >
            {status === 'closed' ? 'Permanently close period' : 'Save status'}
          </Button>
        )}
      </Stack>
    </Stack>
  )
}
