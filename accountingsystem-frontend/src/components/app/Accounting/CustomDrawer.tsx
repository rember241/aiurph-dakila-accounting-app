import React from 'react'

import { Drawer, Stack } from '@mui/material'
import Box from '@mui/material/Box'
import Typography from '@mui/material/Typography'
import IconButton from '@mui/material/IconButton'
import Divider from '@mui/material/Divider'

export type CustomDrawerProps = {
  open: boolean
  onClose: () => void

  //   UI Options
  title?: React.ReactNode
  subtitle?: React.ReactNode
  showCloseButton?: boolean
  showHeaderDivider?: boolean
  allowDismiss?: boolean

  //   Layout
  width?: number | string
  anchor?: 'left' | 'right' | 'top' | 'bottom'
  keepMountedOnMobile?: boolean

  // Drawer children/content
  children: React.ReactNode
}

/**
 * Standard right-side drawer shell for create/edit flows.
 *
 * Feature forms pass their own content in, but the header, width handling, and
 * close affordance stay consistent so operators do not have to relearn each
 * module.
 */
function CustomDrawer({
  open,
  onClose,
  title,
  subtitle,
  showCloseButton = true,
  showHeaderDivider = true,
  allowDismiss = false,
  width = 600,
  anchor = 'right',
  keepMountedOnMobile = true,
  children
}: CustomDrawerProps) {
  const headingId = React.useId()

  // Editing requires explicit dismissal; filters and details may opt into Escape.
  const dismiss = allowDismiss ? onClose : undefined

  return (
    <Drawer
      anchor={anchor}
      open={open}
      onClose={dismiss}
      ModalProps={{ keepMounted: keepMountedOnMobile }}
      slotProps={{
        paper: {
          'aria-labelledby': title ? headingId : undefined,
          'aria-label': title ? undefined : 'Details',
          sx: { width, maxWidth: '100vw', overflow: 'hidden' }
        }
      }}
    >
      {(title || subtitle || showCloseButton) && (
        <Stack direction='row' gap={2} sx={{ p: 4 }} justifyContent='space-between' alignItems='flex-start'>
          <Stack gap={1} sx={{ minWidth: 0, overflowWrap: 'anywhere' }}>
            {title && (
              <Typography component='h2' id={headingId} variant='h4' sx={{ lineHeight: 1.2 }}>
                {title}
              </Typography>
            )}
            {subtitle && (
              <Typography variant='body2' color='text.secondary'>
                {subtitle}
              </Typography>
            )}
          </Stack>
          {showCloseButton && (
            <IconButton onClick={onClose} aria-label='Close panel' sx={{ width: 44, height: 44 }}>
              <i className='bx bx-x' aria-hidden />
            </IconButton>
          )}
        </Stack>
      )}
      {showHeaderDivider && <Divider />}
      <Box
        sx={{
          minHeight: 0,
          flex: 1,
          overflow: 'auto',
          scrollPaddingBlock: '16px 100px',
          '& .MuiButton-root': { minHeight: 44 },
          '& .MuiInputBase-root': { minHeight: 44 },
          '& .Mui-focusVisible': { outline: '2px solid var(--primary-action-color)', outlineOffset: -2 }
        }}
      >
        {children}
      </Box>
    </Drawer>
  )
}

export default CustomDrawer
