'use client'

import Box from '@mui/material/Box'
import Stack from '@mui/material/Stack'
import Typography from '@mui/material/Typography'

import type { LegendItemData } from '@views/(protected)/dashboard/types'

export function ChartLegend({ items }: { items: LegendItemData[] }) {
  return (
    <Stack direction='row' gap={4} useFlexGap flexWrap='wrap' component='dl' sx={{ m: 0 }}>
      {items.map(item => (
        <Box key={item.label}>
          <Stack component='dt' direction='row' alignItems='center' gap={1.5}>
            <Box aria-hidden sx={{ width: 10, height: 10, borderRadius: '50%', bgcolor: `${item.tone}.main` }} />
            <Typography variant='caption' color='text.secondary'>
              {item.label}
            </Typography>
          </Stack>
          <Typography
            component='dd'
            variant='h4'
            sx={{ m: 0, fontVariantNumeric: 'tabular-nums', overflowWrap: 'anywhere' }}
          >
            {item.value}
          </Typography>
        </Box>
      ))}
    </Stack>
  )
}
