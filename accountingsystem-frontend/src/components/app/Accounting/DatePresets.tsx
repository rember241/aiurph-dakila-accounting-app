import { Button, Stack } from '@mui/material'
import dayjs, { type Dayjs } from 'dayjs'

import { datePresets, reportDates, type DatePreset } from './reportDates'

type Props = {
  options?: readonly DatePreset[]
  start: Dayjs
  end: Dayjs
  disabled?: boolean
  onSelect: (start: Dayjs, end: Dayjs) => void
}

export default function DatePresets({ options = datePresets, start, end, disabled, onSelect }: Props) {
  const today = dayjs()

  return (
    <Stack direction='row' flexWrap='wrap' gap={1} role='group' aria-label='Date presets'>
      {options.map(preset => {
        const [from, to] = reportDates(preset, today)
        const active = start.isSame(from, 'day') && end.isSame(to, 'day')

        return (
          <Button
            key={preset}
            disabled={disabled}
            aria-pressed={active}
            variant={active ? 'outlined' : 'text'}
            color={active ? 'primary' : 'secondary'}
            onClick={() => onSelect(...reportDates(preset))}
            sx={{ px: 2, minHeight: 44 }}
          >
            {preset}
          </Button>
        )
      })}
    </Stack>
  )
}
