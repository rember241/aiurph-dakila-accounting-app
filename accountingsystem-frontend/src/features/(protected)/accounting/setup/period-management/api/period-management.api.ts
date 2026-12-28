import { setupRequest } from '../../setup-company'
import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'

import type {
  AccountingPeriodsQuery,
  AccountingPeriodsResponse,
  CreateFiscalYearPayload,
  DeleteFiscalYearResponse,
  FiscalYearsQuery,
  FiscalYearsResponse,
  GetCurrentFiscalYearResponse,
  PeriodManagementKpiApiResponse,
  SetCurrentFiscalYearResponse,
  UpdateFiscalYearPayload,
  UpdateFiscalYearResponse,
  TransitionPeriodStatusPayload,
  TransitionPeriodStatusResponse,
  AccountingPeriod
} from '@/features/(protected)/accounting/setup/period-management/models/period-management.types'

function toFiscalYearsParams(query: FiscalYearsQuery) {
  const params = new URLSearchParams()
  const search = query.search?.trim()

  if (search) params.set('search', search)
  if (query.status) params.set('status', query.status)
  if (query.is_current !== undefined) params.set('is_current', query.is_current.toString())
  params.set('page', String((query.page ?? 0) + 1)) // Laravel 1-based
  params.set('pageSize', String(query.pageSize ?? 10))

  return params
}

function toAccountingPeriodsParams(query: AccountingPeriodsQuery) {
  const params = new URLSearchParams()
  const search = query.search?.trim()

  if (search) params.set('search', search)
  if (query.fiscal_year_id) params.set('fiscal_year_id', query.fiscal_year_id)
  if (query.status) params.set('status', query.status)
  if (query.isPaginated !== undefined) params.set('isPaginated', String(query.isPaginated))
  params.set('page', String((query.page ?? 0) + 1)) // Laravel 1-based
  params.set('pageSize', String(query.pageSize ?? 10))

  return params
}

// Fiscal Year Functions

export async function fetchFiscalYears(query: FiscalYearsQuery, companyId: string, signal?: AbortSignal) {
  const params = toFiscalYearsParams(query)

  const res = await laravelBrowserClient.get(
    `/api/v1/accounting/period-management/fiscal-years?${params.toString()}`,
    setupRequest(companyId, signal)
  )

  if (!Array.isArray(res.data?.data) || !Number.isInteger(res.data.total)) throw new Error('Invalid fiscal year list')

  return res.data as FiscalYearsResponse
}

export async function createFiscalYear(payload: CreateFiscalYearPayload, companyId: string) {
  const res = await laravelBrowserClient.post(
    '/api/v1/accounting/period-management/fiscal-years',
    payload,
    setupRequest(companyId)
  )

  if (!res.data?.id || res.data.is_current !== Boolean(payload.is_current)) throw new Error('Creation not confirmed')

  return res.data
}

export async function setCurrentFiscalYear({ id, reason }: { id: string; reason: string }, companyId: string) {
  const res = await laravelBrowserClient.post(
    `/api/v1/accounting/period-management/fiscal-years/${id}/set-current`,
    { reason },
    setupRequest(companyId)
  )

  if (res.data?.id !== id || res.data.is_current !== true) throw new Error('Current fiscal year not confirmed')

  return res.data as SetCurrentFiscalYearResponse
}

export async function getCurrentFiscalYear(companyId: string, signal?: AbortSignal) {
  const res = await laravelBrowserClient.get(
    '/api/v1/accounting/period-management/fiscal-years/current',
    setupRequest(companyId, signal)
  )

  return res.data as GetCurrentFiscalYearResponse
}

export async function updateFiscalYear(id: string, payload: UpdateFiscalYearPayload, companyId: string) {
  const res = await laravelBrowserClient.patch(
    `/api/v1/accounting/period-management/fiscal-years/${id}`,
    payload,
    setupRequest(companyId)
  )

  if (res.data?.data?.id !== id || res.data.data.status !== payload.status) throw new Error('Year update not confirmed')

  return res.data as UpdateFiscalYearResponse
}

export async function deleteFiscalYear(id: string, companyId: string) {
  const res = await laravelBrowserClient.delete(
    `/api/v1/accounting/period-management/fiscal-years/${id}`,
    setupRequest(companyId)
  )

  if (!res.data?.message || res.data.success === false || res.data.errors) throw new Error('Deletion not confirmed')

  return res.data as DeleteFiscalYearResponse
}

export async function fetchPeriodManagementKpi(companyId: string, signal?: AbortSignal) {
  const res = await laravelBrowserClient.get(
    '/api/v1/accounting/period-management/kpi',
    setupRequest(companyId, signal)
  )

  const payload = res.data as PeriodManagementKpiApiResponse

  if (!payload?.data?.closing_progress || payload.data.current_fiscal_year === undefined)
    throw new Error('Invalid summary')

  return payload.data
}

// Per period Functions

export async function fetchAccountingPeriods(query: AccountingPeriodsQuery, companyId: string, signal?: AbortSignal) {
  const params = toAccountingPeriodsParams(query)

  const res = await laravelBrowserClient.get(
    `/api/v1/accounting/period-management/periods?${params.toString()}`,
    setupRequest(companyId, signal)
  )

  if (query.isPaginated !== undefined && !query.isPaginated) return res.data as AccountingPeriod[]

  if (!Array.isArray(res.data?.data) || !Number.isInteger(res.data.total)) throw new Error('Invalid period list')

  return res.data as AccountingPeriodsResponse
}

export async function transitionAccountingPeriodStatus(
  id: string,
  payload: TransitionPeriodStatusPayload,
  companyId: string
) {
  const res = await laravelBrowserClient.patch(
    `/api/v1/accounting/period-management/periods/${id}/status`,
    payload,
    setupRequest(companyId)
  )

  if (res.data?.data?.id !== id || res.data.data.status !== payload.status)
    throw new Error('Period update not confirmed')

  return res.data as TransitionPeriodStatusResponse
}
