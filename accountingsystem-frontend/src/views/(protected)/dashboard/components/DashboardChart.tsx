'use client'

import type { ReactNode } from 'react'

import Box from '@mui/material/Box'
import { Table, TableBody, TableCell, TableContainer, TableHead, TableRow } from '@mui/material'
import Card from '@mui/material/Card'
import CardContent from '@mui/material/CardContent'
import CardHeader from '@mui/material/CardHeader'
import Skeleton from '@mui/material/Skeleton'
import Stack from '@mui/material/Stack'
import Typography from '@mui/material/Typography'
import { useColorScheme, useTheme } from '@mui/material/styles'

import type { ApexOptions } from 'apexcharts'

import AppReactApexCharts from '@/libs/styles/AppReactApexCharts'
import { formatReportMoney } from '@/features/(protected)/accounting/reports/report-money'

import { ChartLegend } from './ChartLegend'
import type { DashboardTone } from '../types'

type Series = { name: string; data: (string | null)[]; tone: DashboardTone }

type Props = {
  title: string
  subtitle: string
  labels: string[]
  series: Series[]
  type: 'area' | 'bar'
  loading: boolean
  emptyMessage: string
  children?: ReactNode
  icon: string
  asOf: string
}

const axisAmount = new Intl.NumberFormat(undefined, { notation: 'compact', maximumFractionDigits: 1 })

export function DashboardChart({
  title,
  subtitle,
  labels,
  series,
  type,
  loading,
  emptyMessage,
  children,
  icon,
  asOf
}: Props) {
  const theme = useTheme()
  const { mode, systemMode } = useColorScheme()
  const colorMode = mode === 'system' ? systemMode : mode
  const palette = (colorMode && theme.colorSchemes?.[colorMode]?.palette) || theme.palette
  const visibleSeries = series.filter(item => item.data.some(value => value !== null))
  const colors = visibleSeries.map(item => palette[item.tone].main)

  const options: ApexOptions = {
    chart: { toolbar: { show: false }, zoom: { enabled: false }, foreColor: palette.text.secondary },
    colors,
    dataLabels: { enabled: false },
    grid: { borderColor: palette.divider, strokeDashArray: 4 },
    legend: { show: visibleSeries.length > 1, position: 'bottom', horizontalAlign: 'center' },
    markers: { size: type === 'area' ? 4 : 0, strokeColors: palette.background.paper, hover: { sizeOffset: 2 } },
    stroke: { curve: 'straight', width: type === 'area' ? 3 : 0 },
    fill: type === 'area' ? { type: 'gradient', gradient: { opacityFrom: 0.54, opacityTo: 0.06 } } : { opacity: 1 },
    plotOptions: { bar: { columnWidth: '54%', borderRadius: 3 } },
    tooltip: {
      shared: true,
      intersect: false,
      y: {
        formatter: (_, { seriesIndex, dataPointIndex }) =>
          formatReportMoney(visibleSeries[seriesIndex]?.data[dataPointIndex])
      }
    },
    xaxis: { categories: labels, axisBorder: { show: false }, axisTicks: { show: false } },
    yaxis: { forceNiceScale: true, labels: { formatter: value => axisAmount.format(value) } }
  }

  return (
    <Card component='section' aria-label={title} sx={{ height: '100%', display: 'flex', flexDirection: 'column' }}>
      <CardHeader
        avatar={
          <Box
            aria-hidden
            sx={{
              display: 'grid',
              placeItems: 'center',
              width: 40,
              height: 40,
              borderRadius: 2,
              fontSize: 23,
              bgcolor: `${series[0].tone}.lightOpacity`,
              color: `${series[0].tone}.main`
            }}
          >
            <i className={icon} />
          </Box>
        }
        title={
          <Typography variant='h5' component='h2'>
            {title}
          </Typography>
        }
        subheader={subtitle}
      />
      <CardContent sx={{ pt: 0, flex: 1, display: 'flex', flexDirection: 'column' }}>
        {loading ? (
          <Skeleton variant='rounded' height={210} />
        ) : visibleSeries.length ? (
          <>
            <Stack spacing={1} sx={{ mb: 2 }}>
              <Typography variant='caption' color='text.secondary'>
                As of {asOf}
              </Typography>
              <ChartLegend
                items={series.map(({ name, data, tone }) => {
                  const latest = data.at(-1)

                  return { label: name, value: formatReportMoney(latest), tone }
                })}
              />
              {children}
            </Stack>
            <Box sx={{ mt: 'auto', minWidth: 0 }}>
              <AppReactApexCharts
                type={type}
                height={218}
                series={visibleSeries.map(({ name, data }) => ({
                  name, data: data.map(value => value === null ? null : Number(value))
                }))}
                options={options}
              />
            </Box>
            <Box component='details' sx={{ mt: 1, borderTop: 1, borderColor: 'divider' }}>
              <Box component='summary' sx={{ pt: 2, cursor: 'pointer', typography: 'body2', color: 'text.primary' }}>
                Monthly figures
              </Box>
              <TableContainer>
                <Table size='small' aria-label={`${title} monthly figures in ledger units`}>
                  <TableHead>
                    <TableRow>
                      <TableCell>Month</TableCell>
                      {series.map(item => (
                        <TableCell key={item.name} align='right'>
                          {item.name}
                        </TableCell>
                      ))}
                    </TableRow>
                  </TableHead>
                  <TableBody>
                    {labels.map((label, index) => (
                      <TableRow key={label}>
                        <TableCell component='th' scope='row'>
                          {index === labels.length - 1 ? `${label} (to date)` : label}
                        </TableCell>
                        {series.map(({ name, data }) => (
                          <TableCell key={name} align='right' sx={{ fontVariantNumeric: 'tabular-nums' }}>
                            {formatReportMoney(data[index])}
                          </TableCell>
                        ))}
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              </TableContainer>
            </Box>
          </>
        ) : (
          <Stack alignItems='center' justifyContent='center' sx={{ height: 210 }}>
            <Typography variant='body2' color='text.secondary'>
              {emptyMessage}
            </Typography>
          </Stack>
        )}
      </CardContent>
    </Card>
  )
}
