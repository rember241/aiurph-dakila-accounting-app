import assert from 'node:assert/strict'
import { test } from 'node:test'

import {
  canCloseYearInSettings,
  canSetCurrent,
  currentProgress,
  yearProgress
} from '../../src/features/(protected)/accounting/setup/period-management/utils/closure'
import {
  reasonSchema,
  transitionPeriodStatusSchema,
  updateFiscalYearSchema
} from '../../src/features/(protected)/accounting/setup/period-management/models/period-management.schema'
import type { FiscalYear } from '../../src/features/(protected)/accounting/setup/period-management/models/period-management.types'

const year: FiscalYear = {
  id: 'fy',
  code: '2026',
  name: 'FY 2026',
  start_date: '2026-01-01',
  end_date: '2026-12-31',
  status: 'closed',
  is_current: false,
  closed_at: null,
  periods_count: 12,
  closed_periods_count: 5,
  created_at: '',
  updated_at: ''
}

test('prepared years are eligible, current, final and unverifiable years are not', () => {
  assert.equal(canSetCurrent(year), true)
  assert.equal(canSetCurrent({ ...year, is_current: true }), false)

  for (const closed_periods_count of [12, 13, -1, undefined, NaN]) {
    assert.equal(canSetCurrent({ ...year, closed_periods_count }), false)
  }

  assert.equal(yearProgress({ ...year, periods_count: undefined }), null)
  assert.equal(canSetCurrent({ ...year, periods_count: 0, closed_periods_count: 0 }), false)
})

test('year settings only allow closing an open year with all periods final, never activation', () => {
  const current: FiscalYear = { ...year, status: 'open', is_current: true }

  assert.equal(canCloseYearInSettings(year), false)
  assert.equal(canCloseYearInSettings({ ...year, closed_periods_count: 12 }), false)
  assert.equal(canCloseYearInSettings(current), false)
  assert.equal(canCloseYearInSettings({ ...current, closed_periods_count: 12 }), true)
  assert.equal(canCloseYearInSettings({ ...current, periods_count: 0, closed_periods_count: 0 }), false)
})

test('legacy combined counts and inconsistent counts never appear as final progress', () => {
  const kpi = {
    current_fiscal_year: year,
    days_left_in_current_year: 0,
    closing_progress: { closed_periods: 5, total_periods: 12, percentage: 80 }
  }

  assert.equal(currentProgress(kpi), null)
  assert.equal(currentProgress({ ...kpi, closing_progress: { ...kpi.closing_progress, soft_closed_periods: 8 } }), null)
  assert.deepEqual(currentProgress({ ...kpi, closing_progress: { ...kpi.closing_progress, soft_closed_periods: 4 } }), {
    final: 5,
    soft: 4,
    total: 12,
    percentage: 41.67
  })
})

test('audit reasons are trimmed, bounded, and cannot be blank', () => {
  for (const reason of ['', '   ', 'a'.repeat(501)]) {
    assert.equal(reasonSchema.safeParse(reason).success, false)
    assert.equal(transitionPeriodStatusSchema.safeParse({ status: 'closed', reason }).success, false)
    assert.equal(updateFiscalYearSchema.safeParse({ ...year, reason }).success, false)
  }

  assert.equal(transitionPeriodStatusSchema.safeParse({ status: 'closed' }).success, false)
  assert.equal(transitionPeriodStatusSchema.parse({ status: 'soft_closed', reason: ' review ' }).reason, 'review')
  assert.equal(reasonSchema.safeParse('a'.repeat(500)).success, true)
})
