import { useState } from 'react'

import { Alert, Button, MenuItem, Stack, Typography } from '@mui/material'

import CustomTextField from '@core/components/mui/TextField'
import { updateFiscalYearSchema } from '@/features/(protected)/accounting/setup/period-management/models/period-management.schema'
import type {
  FiscalYear,
  FiscalYearStatus,
  UpdateFiscalYearPayload
} from '@/features/(protected)/accounting/setup/period-management/models/period-management.types'
import {
  canCloseYearInSettings,
  yearProgress
} from '@/features/(protected)/accounting/setup/period-management/utils/closure'

type Props = {
  year: FiscalYear
  busy: boolean
  close: () => void
  save: (payload: UpdateFiscalYearPayload) => void
}

export default function FiscalYearSettingsForm({ year, busy, close, save }: Props) {
  const [code, setCode] = useState(year.code)
  const [name, setName] = useState(year.name)
  const [status, setStatus] = useState(year.status)
  const [reason, setReason] = useState('')
  const progress = yearProgress(year)

  const allowStatus = canCloseYearInSettings(year)

  const changed = status !== year.status
  const dirty = changed || code !== year.code || name !== year.name

  const result = updateFiscalYearSchema.safeParse({
    code: code.trim(),
    name: name.trim(),
    status,
    ...(changed ? { reason } : {})
  })

  const errors = result.success ? {} : result.error.flatten().fieldErrors
  const enabled = !busy && dirty && (!changed || allowStatus)

  return (
    <Stack
      spacing={4}
      component='form'
      onSubmit={event => {
        event.preventDefault()
        if (enabled && result.success) save(result.data)
      }}
    >
      <Typography>
        {year.start_date.slice(0, 10)} – {year.end_date.slice(0, 10)} · {year.is_current ? 'Current' : 'Not current'}
      </Typography>
      <CustomTextField
        label='Code'
        required
        value={code}
        disabled={busy}
        onChange={e => setCode(e.target.value)}
        error={!!errors.code}
        helperText={errors.code?.[0]}
      />
      <CustomTextField
        label='Name'
        required
        value={name}
        disabled={busy}
        onChange={e => setName(e.target.value)}
        error={!!errors.name}
        helperText={errors.name?.[0]}
      />
      <Typography>
        {progress ? `${progress.final}/${progress.total} periods finally closed` : 'Final closure counts unavailable'}
      </Typography>
      <CustomTextField
        select
        label='Fiscal year status'
        value={status}
        disabled={busy || !allowStatus}
        onChange={e => setStatus(e.target.value as FiscalYearStatus)}
      >
        <MenuItem value='open'>Open</MenuItem>
        <MenuItem value='closed'>Closed</MenuItem>
      </CustomTextField>
      <Alert severity='info'>
        {year.status === 'open'
          ? 'Post closing journals for each fund with outstanding net earnings, then close all periods. Closing the year removes current status.'
          : !progress
            ? 'Refresh the calendar to check whether this year can be opened.'
            : progress.remaining > 0
              ? 'Use Set current fiscal year in the fiscal years table to open this year. Other open years and their periods will close permanently.'
              : 'This year has no periods available for posting. Final closures cannot be reversed.'}
      </Alert>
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
      <Stack direction='row' gap={2} justifyContent='flex-end'>
        <Button onClick={close} disabled={busy}>
          Cancel
        </Button>
        <Button type='submit' variant='contained' disabled={!enabled || !result.success}>
          Save
        </Button>
      </Stack>
    </Stack>
  )
}
