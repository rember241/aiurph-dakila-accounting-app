import Link from 'next/link'

import Box from '@mui/material/Box'
import Card from '@mui/material/Card'
import CardActionArea from '@mui/material/CardActionArea'
import Typography from '@mui/material/Typography'

import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'

const actions = [
  {
    label: 'Record a journal entry',
    href: '/accounting/transactions/journal-entries/new',
    icon: 'bx-edit',
    abilities: [APP_ABILITIES.journalCreate]
  },
  {
    label: 'Find an account',
    href: '/accounting/setup/accounts',
    icon: 'bx-list-ul',
    abilities: [APP_ABILITIES.accountingRead]
  },
  {
    label: 'Compare debits and credits',
    href: '/accounting/reports/trial-balance',
    icon: 'bx-spreadsheet',
    abilities: [APP_ABILITIES.accountingRead]
  },
  {
    label: 'Review cash flow',
    href: '/accounting/reports/cash-flow',
    icon: 'bx-trending-up',
    abilities: [APP_ABILITIES.accountingRead]
  },
  {
    label: 'Look up fund sources',
    href: '/accounting/setup/fund-sources',
    icon: 'bx-wallet-alt',
    abilities: [APP_ABILITIES.accountingRead, APP_ABILITIES.journalRead]
  },
  {
    label: 'Check accounting periods',
    href: '/accounting/setup/periods',
    icon: 'bx-calendar',
    abilities: [APP_ABILITIES.periodRead]
  }
]

export function DashboardQuickActions({ canAny }: { canAny: (abilities: readonly string[]) => boolean }) {
  const visibleActions = actions.filter(action => canAny(action.abilities))

  if (!visibleActions.length) return null

  return (
    <Box
      component='nav'
      aria-labelledby='overview-quick-actions-title'
      sx={{
        display: 'grid',
        gridTemplateColumns: {
          xs: 'repeat(2, minmax(0, 1fr))',
          sm: 'repeat(3, minmax(0, 1fr))',
          lg: 'repeat(6, minmax(0, 1fr))'
        },
        gap: { xs: 2, md: 3 }
      }}
    >
      <Box sx={{ gridColumn: '1 / -1' }}>
        <Typography id='overview-quick-actions-title' component='h2' variant='h5'>
          Quick actions
        </Typography>
        <Typography variant='body2' color='text.secondary'>
          Shortcuts for everyday bookkeeping and financial reviews.
        </Typography>
      </Box>
      {visibleActions.map(({ label, href, icon }) => (
        <Card
          key={href}
          variant='outlined'
          sx={{ '&:focus-within': { outline: '2px solid', outlineColor: 'primary.main', outlineOffset: 2 } }}
        >
          <CardActionArea
            component={Link}
            href={href}
            sx={{
              display: 'flex',
              flexDirection: 'column',
              justifyContent: 'center',
              gap: 2,
              px: 2,
              py: 3,
              minHeight: 106,
              height: '100%',
              textAlign: 'center',
              '&:hover': { bgcolor: 'action.hover' }
            }}
          >
            <Box component='i' className={icon} aria-hidden='true' sx={{ fontSize: 38, color: 'primary.main' }} />
            <Typography variant='subtitle2' component='span'>
              {label}
            </Typography>
          </CardActionArea>
        </Card>
      ))}
    </Box>
  )
}
