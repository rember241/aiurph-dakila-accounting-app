import { useId, useState, type Dispatch, type SetStateAction } from 'react'

import { Button, Menu, MenuItem, Stack, Typography } from '@mui/material'
import { DatePicker, LocalizationProvider } from '@mui/x-date-pickers'
import { AdapterDayjs } from '@mui/x-date-pickers/AdapterDayjs'
import dayjs, { type Dayjs } from 'dayjs'

import {
  useAccountingPeriodsQuery,
  useGetCurrentFiscalYearQuery
} from '@/features/(protected)/accounting/setup/period-management/api/period-management.queries'
import type { AccountingPeriod } from '@/features/(protected)/accounting/setup/period-management/models/period-management.types'
import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'

import DatePresets from './DatePresets'

type Props = {
  disabled: boolean
  startDate: Dayjs
  endDate: Dayjs
  setStartDate: Dispatch<SetStateAction<Dayjs>>
  setEndDate: Dispatch<SetStateAction<Dayjs>>
}

function AccountingPeriods({ disabled, onSelect }: { disabled: boolean; onSelect: (from: Dayjs, to: Dayjs) => void }) {
  const [anchor, setAnchor] = useState<HTMLElement | null>(null)
  const menuId = useId()

  return (
    <>
      <Button
        disabled={disabled}
        aria-haspopup='menu'
        aria-expanded={!!anchor}
        aria-controls={anchor ? menuId : undefined}
        onClick={event => setAnchor(event.currentTarget)}
        endIcon={<i className='bx-chevron-down' aria-hidden />}
      >
        Accounting periods
      </Button>
      {anchor && <PeriodMenu id={menuId} anchor={anchor} onClose={() => setAnchor(null)} onSelect={onSelect} />}
    </>
  )
}

// Only request fiscal periods when an authorized operator opens the list.
function PeriodMenu({
  id,
  anchor,
  onClose,
  onSelect
}: {
  id: string
  anchor: HTMLElement
  onClose: () => void
  onSelect: (from: Dayjs, to: Dayjs) => void
}) {
  const year = useGetCurrentFiscalYearQuery()

  const periods = useAccountingPeriodsQuery<AccountingPeriod[]>(
    { fiscal_year_id: year.data?.id, isPaginated: false },
    { enabled: !!year.data?.id }
  )

  const message =
    year.isError || periods.isError
      ? 'Unable to load accounting periods'
      : year.isLoading || periods.isLoading
        ? 'Loading periods…'
        : !periods.data?.length
          ? 'No current accounting periods'
          : null

  return (
    <Menu id={id} open anchorEl={anchor} onClose={onClose} slotProps={{ list: { 'aria-label': 'Accounting periods' } }}>
      {message ? (
        <MenuItem disabled>{message}</MenuItem>
      ) : (
        periods.data?.map(period => (
          <MenuItem
            key={period.id}
            onClick={() => {
              onSelect(dayjs(period.start_date.slice(0, 10)), dayjs(period.end_date.slice(0, 10)))
              onClose()
            }}
            sx={{ minHeight: 44 }}
          >
            <Stack>
              {period.name}
              <Typography variant='caption' color='text.secondary'>
                {dayjs(period.start_date.slice(0, 10)).format('D MMM YYYY')} – {dayjs(period.end_date.slice(0, 10)).format('D MMM YYYY')}
              </Typography>
            </Stack>
          </MenuItem>
        ))
      )}
    </Menu>
  )
}

export default function PeriodRangePicker({ disabled, startDate, endDate, setStartDate, setEndDate }: Props) {
  const { can } = useCurrentTenantAccess()

  function select(from: Dayjs, to: Dayjs) {
    setStartDate(from)
    setEndDate(to)
  }

  return (
    <LocalizationProvider dateAdapter={AdapterDayjs}>
      <Stack gap={2} sx={{ width: '100%', minWidth: 0 }} alignItems='flex-start'>
        <DatePresets start={startDate} end={endDate} disabled={disabled} onSelect={select} />
        <Stack direction='row' flexWrap='wrap' gap={3} sx={{ width: '100%' }}>
          {(['From', 'To'] as const).map(label => (
            <DatePicker
              key={label}
              label={label}
              disabled={disabled}
              value={label === 'From' ? startDate : endDate}
              onChange={value => (label === 'From' ? setStartDate : setEndDate)(value ?? dayjs(null))}
              sx={{ flex: '1 1 190px', minWidth: 0, '& .MuiPickersInputBase-root': { minHeight: 44 } }}
              slotProps={{ textField: { size: 'small' }, openPickerButton: { sx: { width: 44, height: 44 } } }}
            />
          ))}
        </Stack>
        {can(APP_ABILITIES.periodRead) && <AccountingPeriods disabled={disabled} onSelect={select} />}
      </Stack>
    </LocalizationProvider>
  )
}
