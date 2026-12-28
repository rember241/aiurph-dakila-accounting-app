import { createContext, useContext, useEffect, useId, useLayoutEffect, useRef, useState } from 'react'

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import {
  canExport,
  canReleaseReport,
  checkedDownload,
  reportRejection,
  reportRequest,
  type ReportContext
} from './report-request'
import { reportReviewGuidance, rejectReportDownload } from './report-date-review'
import { useLedgerFigures, useLedgerReview, useReportAccess } from './useReportAccess'
import downloadReport from '@/utils/downloadReport'

type Format = 'pdf' | 'csv' | 'xlsx'
type Rejection = ReturnType<typeof reportRejection>

// The access check unmounts the report. Keep the rejection above that boundary
// so a fresh permission response cannot silently regenerate rejected figures.
export const ReportRejectionContext = createContext<{
  reason: Rejection
  setReason: (reason: Rejection) => void
} | null>(null)

export function useExportableReport<Filters, Data>(
  name: string,
  companyId: string,
  draft: Filters,
  enabled: boolean,
  load: (filters: Filters, context: ReportContext) => Promise<{
    data: Data; version: string; currencyReview?: string; currencyCode: 'PHP' | null
  }>,
  download: (
    query: Filters & { fileType: Format },
    version: string,
    context: ReportContext
  ) => Promise<{ blob: Blob; filename: string }>
) {
  const report = useSubmittedReport(name, companyId, draft, enabled, load, (filters, snapshot, context, fileType) =>
    checkedDownload(
      filters,
      snapshot,
      () => download({ ...filters, fileType }, snapshot.version, context),
      applied => load(applied, context)
    )
  )

  return { ...report, data: report.data?.data, currencyReview: report.data?.currencyReview, currencyCode: report.data?.currencyCode }
}

export function useSubmittedReport<Filters, Data>(
  name: string,
  companyId: string,
  draft: Filters,
  enabled: boolean,
  load: (filters: Filters, context: ReportContext) => Promise<Data>,
  download?: (
    filters: Filters,
    snapshot: Data,
    context: ReportContext,
    fileType: Format
  ) => Promise<{ blob: Blob; filename: string }>
) {
  const client = useQueryClient()
  const access = useReportAccess()
  const scope = enabled && companyId === access.companyId ? access.scope : undefined
  const boundary = useContext(ReportRejectionContext)
  const [request, setRequest] = useState({ scope, generation: 0, filters: draft })
  const sameScope = request.scope === scope
  const options = reportRequest(name, companyId, `${useId()}:${scope}`, request, load)

  const [rejected, setRejected] = useState<{
    review?: { message: string; at: number }
    reason?: Rejection
  }>()

  const query = useQuery({ ...options, enabled: !!scope && sameScope && !rejected && !boundary?.reason })
  const [previous, setPrevious] = useState<typeof query.data>()
  const review = useLedgerReview(query, rejected?.review)

  const reason = boundary?.reason ?? rejected?.reason ?? reportRejection(query.error)

  const denied = !scope || reason === 'denied'
  const withheld = !!review || denied || !!reason || !sameScope
  const figures = useLedgerFigures(query, withheld)

  useEffect(() => {
    if (reason && boundary && !boundary.reason) boundary.setReason(reason)
  }, [boundary, reason])

  // Keep the entire last successful snapshot, never placeholder rows paired with draft dates.
  if (!sameScope) {
    setPrevious(undefined)
    setRejected(undefined)
    setRequest({ scope, generation: request.generation + 1, filters: draft })
  } else if (withheld) {
    if (previous) setPrevious(undefined)
  } else if (query.isSuccess && figures !== previous) setPrevious(figures)

  const snapshot = withheld ? undefined : figures ?? previous
  const ready = !!snapshot && canExport(query) && !query.isStale
  const active = useRef<typeof query.data>(undefined)
  const pendingFile = useRef<AbortController | undefined>(undefined)

  useLayoutEffect(() => {
    active.current = ready ? snapshot : undefined

    return () => {
      active.current = undefined
      pendingFile.current?.abort()
    }
  }, [ready, snapshot])

  const current = () =>
    access.current() && canReleaseReport(snapshot, active.current, client.getQueryState(options.queryKey))

  // Withdraw the file synchronously when a child request rejects its parent,
  // even if the CSV promise resolves before React commits the new state.
  const rejectSnapshot = (error: unknown) => {
    const message = reportReviewGuidance(error)
    const failure = message ? undefined : reportRejection(error)

    if ((!message && !failure) || !snapshot || active.current !== snapshot) return
    active.current = undefined
    pendingFile.current?.abort()
    setRejected({ reason: failure, review: message ? { message, at: Date.now() } : undefined })
  }

  const file = useMutation({
    mutationKey: [...options.queryKey, 'download'],
    networkMode: 'always',
    mutationFn: async ({ fileType, signal }: { fileType: Format; signal: AbortSignal }) => {
      if (signal.aborted || !snapshot || !download || !current()) return

      const result = await download(snapshot.filters, snapshot.data, { companyId, signal }, fileType)
        .catch(rejectReportDownload)
        .catch(error => {
          if (signal.aborted) return

          rejectSnapshot(error)

          throw error
        })

      if (!result || signal.aborted || !current()) return

      if (!(result.blob instanceof Blob) || !result.blob.size || /json|text\/html/i.test(result.blob.type)) {
        throw new Error('Invalid report file')
      }

      return result
    },
    retry: false
  })

  const submit = (filters: Filters) => {
    if (pendingFile.current && !pendingFile.current.signal.aborted) return
    active.current = undefined
    pendingFile.current?.abort()
    file.reset()
    boundary?.setReason(undefined)
    setRejected(undefined)
    setRequest(prev => ({ scope, generation: prev.generation + 1, filters }))
  }

  return {
    data: snapshot?.data,
    applied: snapshot?.filters,
    error: query.isError || !!review || denied || !!reason,
    denied,
    review,
    downloadError: file.isError,
    exporting: file.isPending,
    staleDownload: reason === 'changed',
    rejectSnapshot,
    busy: query.fetchStatus !== 'idle',
    paused: query.isPaused,
    ready,
    generate: () => submit(draft),
    submit,
    retry: () => submit(request.filters),
    print: () => {
      if (!pendingFile.current && current()) window.print()
    },
    download: download
      ? (format: Format, partial = false) => {
          if (!current() || (pendingFile.current && !pendingFile.current.signal.aborted)) return
          const controller = new AbortController()

          pendingFile.current = controller
          file.mutate(
            { fileType: format, signal: controller.signal },
            {
              onSettled: () => {
                if (pendingFile.current === controller) pendingFile.current = undefined
              },
              onSuccess: result => {
                if (result && !controller.signal.aborted && current())
                  downloadReport(result.blob, partial ? `Partial_${result.filename}` : result.filename)
              }
            }
          )
        }
      : undefined
  }
}
