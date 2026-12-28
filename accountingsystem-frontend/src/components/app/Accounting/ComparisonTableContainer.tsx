import type { ReactNode } from 'react'

import TableContainer from '@mui/material/TableContainer'

export default function ComparisonTableContainer({ label, children }: { label: string; children: ReactNode }) {
  return (
    <TableContainer
      tabIndex={0}
      role='region'
      aria-label={label}
      sx={theme => ({
        overflowX: 'auto',
        '& .MuiIconButton-root': { width: 44, height: 44 },
        '& button.MuiLink-root': { minHeight: 44, textAlign: 'start' },
        '& .MuiTableCell-alignRight .MuiTypography-subtitle2': {
          color: 'text.primary',
          fontVariantNumeric: 'tabular-nums'
        },

        // The pinned account column can cover every figure on a phone.
        [theme.breakpoints.down('sm')]: {
          '& .MuiTableCell-root': { px: 1, left: 'auto' },
          '& .MuiTableCell-head': { minWidth: 124 },
          '& .MuiTableCell-root:first-of-type': { width: 'auto', overflowWrap: 'anywhere' }
        },
        '@media print': {
          overflow: 'visible',
          '& .MuiTableCell-root': { position: 'static', minWidth: 0, width: 'auto' },
          '& .MuiIconButton-root': { display: 'none' },
          '& button.MuiLink-root': { minHeight: 0 }
        }
      })}
    >
      {children}
    </TableContainer>
  )
}
