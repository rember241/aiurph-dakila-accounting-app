import { useId, useState } from 'react'

import { Alert, Box, Button, Paper, Stack, Typography } from '@mui/material'

import { money, type Overview } from '@/features/(protected)/accounting/reports/fund-overview/api'

const summary = [
  ['opening', 'Opening position'],
  ['change', 'Change this period'],
  ['closing', 'Closing position']
] as const

const unassignedFields = [
  ['opening', 'Opening'],
  ['operating', 'Operating result'],
  ['other', 'Other changes'],
  ['change', 'Change'],
  ['closing', 'Closing'],
  ['difference', 'Difference']
] as const

export default function PositionSummary({ data }: { data: Overview }) {
  const { totals, funds, unassigned } = data
  const issues = [...new Set([...data.issues, ...(unassigned?.issues ?? [])])]
  const id = useId()
  const [expanded, setExpanded] = useState(!!unassigned || data.incomplete)
  const flagged = funds.filter(fund => fund.issues.length || fund.difference !== '0.00')
  const needsReview = !!(issues.length || unassigned || flagged.length || totals.difference !== '0.00')

  return (
    <>
      {data.incomplete && (
        <Alert severity='warning'>
          Incomplete positions. Figures include only classified accounts. Review excluded entries below before using
          these totals.
        </Alert>
      )}
      <Paper
        component='section'
        aria-label='Company positions'
        variant='outlined'
        sx={{
          display: 'grid',
          gridTemplateColumns: { xs: '1fr', sm: 'repeat(3, minmax(0, 1fr))' },
          borderRadius: 3,
          overflow: 'hidden'
        }}
      >
        {summary.map(([key, label]) => {
          const amount = totals[key]
          const deficit = key !== 'change' && amount.startsWith('-')

          return (
            <Box
              key={key}
              sx={{
                px: { xs: 3, md: 5.5 },
                py: { xs: 3, md: 5 },
                bgcolor: key === 'closing' ? 'primary.lighterOpacity' : undefined
              }}
            >
              <Typography variant='body2' color='text.secondary'>
                {label}
                {deficit && ' · Deficit'}
              </Typography>
              <Typography
                component='div'
                fontWeight={700}
                sx={{
                  mt: 1,
                  lineHeight: 1.25,
                  fontSize: 'clamp(1.25rem, 2.1vw, 1.875rem)',
                  color: key === 'closing' && !deficit ? 'var(--primary-action-color)' : 'text.primary'
                }}
              >
                {key === 'change' && !amount.startsWith('-') && amount !== '0.00' && '+'}
                {money(amount)}
              </Typography>
            </Box>
          )
        })}
      </Paper>
      <Box>
        <Stack direction='row' alignItems='center' flexWrap='wrap' gap={2}>
          <Typography variant='body2' color='text.secondary'>
            Position is posted assets less liabilities. It is not available cash or permission to spend.
          </Typography>
          <Button
            aria-expanded={expanded}
            aria-controls={id}
            onClick={() => setExpanded(!expanded)}
            endIcon={<i className={expanded ? 'bx-chevron-up' : 'bx-chevron-down'} aria-hidden />}
            sx={{ color: 'text.primary', bgcolor: needsReview ? 'warning.lightOpacity' : 'primary.lighterOpacity' }}
          >
            {needsReview ? 'Review exceptions' : 'Company reconciliation'}
            {unassigned && ' · Unassigned entries'}
          </Button>
        </Stack>
        <Paper
          id={id}
          component='section'
          aria-label='Company reconciliation'
          hidden={!expanded}
          variant='outlined'
          sx={{ p: 4, mt: 2, borderRadius: 3 }}
        >
          <Typography variant='h6' component='h2'>
            Company reconciliation
          </Typography>
          <Typography variant='body2' sx={{ my: 2 }}>
            Closing position less equity and unclosed earnings: <strong>{money(totals.difference)}</strong>
          </Typography>
          {issues.length > 0 && (
            <Box component='ul' sx={{ paddingInlineStart: 5, typography: 'body2' }}>
              {issues.map(issue => (
                <li key={issue}>{issue}</li>
              ))}
            </Box>
          )}
          {flagged.length > 0 && (
            <Typography variant='body2' sx={{ mt: 2 }}>
              Funds with issues: {flagged.length}. Expand each fund’s review below for its closing difference and
              issues.
            </Typography>
          )}
          {unassigned && (
            <Box sx={{ mt: 3, borderTop: 1, borderColor: 'divider', pt: 3 }}>
              <Typography variant='subtitle1' component='h3'>
                Unassigned
              </Typography>
              <Typography variant='body2' color='text.secondary'>
                These entries are included in company totals, not in the fund table.
              </Typography>
              <Box
                component='dl'
                sx={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(130px, 1fr))', gap: 3, mt: 3 }}
              >
                {unassignedFields.map(([key, label]) => (
                  <Box key={key}>
                    <Typography component='dt' variant='body2' color='text.secondary'>
                      {label}
                    </Typography>
                    <Typography component='dd' fontWeight={700}>
                      {money(unassigned[key])}
                    </Typography>
                  </Box>
                ))}
              </Box>
            </Box>
          )}
        </Paper>
      </Box>
    </>
  )
}
