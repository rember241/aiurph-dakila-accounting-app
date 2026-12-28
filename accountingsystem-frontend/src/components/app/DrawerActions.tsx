import type { ReactNode } from 'react'

import Stack from '@mui/material/Stack'

export default function DrawerActions({ children }: { children: ReactNode }) {
  return (
    <Stack
      direction='row'
      gap={2}
      flexWrap='wrap'
      justifyContent='flex-end'
      alignItems='center'
      sx={{
        width: '100%',
        position: 'sticky',
        bottom: 0,
        zIndex: 2,
        bgcolor: 'background.paper',
        borderTop: 1,
        borderColor: 'divider',
        py: 3,
        '@media (max-height: 480px)': { position: 'static' }
      }}
    >
      {children}
    </Stack>
  )
}
