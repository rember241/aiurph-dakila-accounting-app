import type { FiscalYear, PeriodManagementKpiResponse } from '../models/period-management.types'

function count(value: unknown): value is number {
  return typeof value === 'number' && Number.isSafeInteger(value) && value >= 0
}

export function yearProgress({ periods_count: total, closed_periods_count: final }: FiscalYear) {
  if (!count(total) || !count(final) || final > total) return null

  return { total, final, remaining: total - final, percentage: total ? (100 * final) / total : 0 }
}

export function canSetCurrent(year: FiscalYear) {
  return year.is_current === false && (yearProgress(year)?.remaining ?? 0) > 0
}

export function canCloseYearInSettings(year: FiscalYear) {
  const progress = yearProgress(year)

  return year.status === 'open' && !!progress && progress.total > 0 && progress.remaining === 0
}

export function currentProgress(kpi?: PeriodManagementKpiResponse | null) {
  const progress = kpi?.closing_progress

  if (!progress || !kpi?.current_fiscal_year) return null

  // Older servers included soft closures in closed_periods. Never label that as final.
  const { closed_periods: final, soft_closed_periods: soft, total_periods: total } = progress

  if (!count(final) || !count(soft) || !count(total) || final + soft > total) return null

  return { final, soft, total, percentage: total ? Math.round((10000 * final) / total) / 100 : 0 }
}
