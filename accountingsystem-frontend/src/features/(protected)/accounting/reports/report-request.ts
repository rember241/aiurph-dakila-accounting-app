import { replaceEqualDeep } from '@tanstack/react-query'
import { isAxiosError } from 'axios'

import { companyRequest } from '@/lib/axios/company-request'
import { reportReviewGuidance } from './report-date-review'

export type ReportContext = { companyId: string; signal: AbortSignal }

// Bind each request to the company shown in this tab, even if another tab
// has replaced the session cookie. Laravel rejects a mismatch with HTTP 409.
export function reportConfig({ companyId, signal }: { companyId: string; signal?: AbortSignal }) {
  return companyRequest(companyId, signal)
}

export class ReportChangedError extends Error {}

// A 409 can mean either the report version or the session company changed.
// Both require revoking the displayed figures and verifying access again.
export function reportRejection(error: unknown) {
  if (error instanceof ReportChangedError) return 'changed'

  const status = isAxiosError(error)
    ? error.response?.status
    : error instanceof Error && 'status' in error
      ? error.status
      : undefined

  // Tenant middleware also returns 404 when the company is no longer accessible.
  if (status === 401 || status === 403 || status === 404) return 'denied'

  // Ledger holds have their own recovery path. Refreshing access here would
  // remount the page and replace the dated review guidance with a version error.
  if (status === 409 && !reportReviewGuidance(error)) return 'changed'

  // Errors on downloads arrive as Blobs. Identify versioned requests even
  // when an intermediary removed the header before Laravel validated it.
  if (status === 422 && isAxiosError(error)) {
    const versioned = error.config?.headers?.has?.('X-Report-Version')
    const fundDetail = /\/fund-overview\/(lines|download)(?:\?|$)/.test(error.config?.url ?? '')

    if (versioned || fundDetail || error.response?.data?.errors?.['X-Report-Version']) return 'changed'
  }
}

// In addition to server version checks, catch changes during file generation
// by rereading the same submitted report before releasing the file.
export async function checkedDownload<Filters, Data, File>(
  filters: Filters,
  preview: Data,
  download: () => Promise<File>,
  load: (filters: Filters) => Promise<Data>
) {
  const file = await download()
  const latest = await load(filters)

  if (replaceEqualDeep(preview, latest) !== preview) throw new ReportChangedError()

  return file
}

function revalidate(query: { state: { status: string } }) {
  return query.state.status === 'success' ? ('always' as const) : false
}

export function reportRequest<Filters, Data>(
  name: string,
  companyId: string,
  instance: string,
  request: { generation: number; filters: Filters },
  load: (filters: Filters, context: ReportContext) => Promise<Data>
) {
  return {
    // Each submission gets its own observer key, even a retry with identical filters.
    queryKey: [name, companyId, instance, request.generation, request.filters] as const,
    queryFn: async ({ signal }: { signal: AbortSignal }) => {
      if (!companyId.trim()) throw new Error('Select a company first.')
      const data = await load(request.filters, { companyId, signal })

      if (data == null) throw new Error('No report returned')

      return { data, filters: request.filters }
    },
    retry: false,
    gcTime: 0,
    staleTime: Infinity,
    refetchOnWindowFocus: revalidate,
    refetchOnReconnect: revalidate,
    structuralSharing: false
  }
}

export function canExport(state?: { status: string; fetchStatus: string; isInvalidated?: boolean }) {
  return state?.status === 'success' && state.fetchStatus === 'idle' && !state.isInvalidated
}

export function isPartialStatement(selected: string[], available: { id: string }[]) {
  const ids = new Set(selected)

  return ids.size !== available.length || available.some(account => !ids.delete(account.id))
}

// Equal totals after a refresh do not make a pending download current again.
export function canReleaseReport(
  snapshot: unknown,
  active: unknown,
  state?: { status: string; fetchStatus: string; isInvalidated?: boolean; data: unknown }
) {
  return !!snapshot && active === snapshot && state?.data === snapshot && canExport(state)
}
