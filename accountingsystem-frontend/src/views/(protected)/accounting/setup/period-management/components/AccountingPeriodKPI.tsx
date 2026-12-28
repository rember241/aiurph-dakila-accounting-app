import { Alert, LinearProgress, Stack, Typography } from '@mui/material'

import CustomKPICard from '@components/app/Accounting/CustomKPICard'
import type { PeriodManagementKpiResponse } from '@/features/(protected)/accounting/setup/period-management/models/period-management.types'
import { currentProgress } from '@/features/(protected)/accounting/setup/period-management/utils/closure'

export default function AccountingPeriodKPI({ kpi }: { kpi: PeriodManagementKpiResponse }) {
  const year = kpi.current_fiscal_year
  const progress = currentProgress(kpi)

  if (!year) return <Alert severity='info'>No current fiscal year.</Alert>

  return (
    <Stack direction={{ xs: 'column', sm: 'row' }} gap={3} sx={{ mb: 4, '& > *': { flex: 1 } }}>
      <CustomKPICard label='Current fiscal year' iconString='bx-calendar' value={year.code} iconColor='primary'>
        <Typography variant='body2'>
          {year.start_date.slice(0, 10)} – {year.end_date.slice(0, 10)}
        </Typography>
        <Typography variant='body2'>
          {year.status === 'closed' ? 'Closed' : `${kpi.days_left_in_current_year} days left`}
        </Typography>
      </CustomKPICard>
      {progress ? (
        <>
          <CustomKPICard
            label='Final close progress'
            iconString='bx-pie-chart'
            iconColor='success'
            value={`${progress.final}/${progress.total}`}
          >
            <Typography variant='body2'>{progress.percentage}% finally closed</Typography>
            <LinearProgress aria-label='Final close progress' variant='determinate' value={progress.percentage} />
          </CustomKPICard>
          <CustomKPICard
            label='Soft-closed periods'
            iconString='bx-time-five'
            iconColor='warning'
            value={progress.soft}
          >
            <Typography variant='body2'>Excluded from final close progress</Typography>
          </CustomKPICard>
        </>
      ) : (
        <Alert severity='warning'>Separate final and soft closure counts are unavailable.</Alert>
      )}
    </Stack>
  )
}
