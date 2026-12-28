import { useId, useState } from 'react'

import { Button, Chip, Menu, MenuItem, Paper, Skeleton, Stack, Typography } from '@mui/material'
import type { ChipProps } from '@mui/material'

const formats = [
  { type: 'csv', label: 'CSV' },
  { type: 'xlsx', label: 'Excel (.xlsx)' },
  { type: 'pdf', label: 'PDF' }
] as const

interface HeaderProps {
  companyName: string
  reportType: string
  dateText: string
  isLoading: boolean
  exporting?: boolean
  handleDownload?: (fileType: 'csv' | 'xlsx' | 'pdf') => void
  handlePrint?: () => void
  status?: {
    label: string
    color: ChipProps['color']
  }
}

function ReportHeader({
  companyName,
  reportType,
  dateText,
  isLoading,
  exporting = false,
  handleDownload,
  handlePrint,
  status
}: HeaderProps) {
  const [anchorEl, setAnchorEl] = useState<HTMLElement | null>(null)
  const menuId = useId()

  return (
    <Paper variant='outlined' sx={{ p: { xs: 3, sm: 4 }, displayPrint: 'none' }}>
      <Stack direction='row' flexWrap='wrap' gap={3} alignItems='center' justifyContent='space-between'>
        <Stack gap={1} sx={{ flex: '1 1 260px', minWidth: 0, overflowWrap: 'anywhere' }}>
          <Stack direction='row' gap={2} alignItems='center' flexWrap='wrap'>
            <Typography variant='h5'>{reportType}</Typography>
            {!isLoading && status && <Chip size='small' label={status.label} color={status.color} variant='tonal' />}
          </Stack>
          <Typography variant='body2' color='text.secondary'>
            {isLoading ? <Skeleton /> : `${companyName} · ${dateText}`}
          </Typography>
        </Stack>

        <Stack direction='row' flexWrap='wrap' gap={2} sx={{ '& .MuiButton-root': { minHeight: 44 } }}>
          {handlePrint && (
            <Button
              variant='outlined'
              color='secondary'
              disabled={isLoading || exporting}
              startIcon={<i className='bx-printer' aria-hidden />}
              onClick={handlePrint}
            >
              Print
            </Button>
          )}
          {handleDownload && (
            <>
              <Button
                variant='outlined'
                disabled={isLoading || exporting}
                aria-haspopup='menu'
                aria-controls={anchorEl ? menuId : undefined}
                aria-expanded={!!anchorEl}
                endIcon={<i className='bx-chevron-down' aria-hidden />}
                onClick={event => setAnchorEl(event.currentTarget)}
              >
                {exporting ? 'Exporting…' : 'Export'}
              </Button>
              <Menu
                id={menuId}
                anchorEl={anchorEl}
                open={!!anchorEl && !isLoading && !exporting}
                onClose={() => setAnchorEl(null)}
                slotProps={{ list: { 'aria-label': 'Export format' } }}
                anchorOrigin={{ vertical: 'bottom', horizontal: 'right' }}
                transformOrigin={{ vertical: 'top', horizontal: 'right' }}
              >
                {formats.map(({ type, label }) => (
                  <MenuItem
                    key={type}
                    sx={{ minWidth: 168, minHeight: 44 }}
                    disabled={isLoading || exporting}
                    onClick={() => {
                      setAnchorEl(null)
                      handleDownload(type)
                    }}
                  >
                    {label}
                  </MenuItem>
                ))}
              </Menu>
            </>
          )}
        </Stack>
      </Stack>
    </Paper>
  )
}

export default ReportHeader
