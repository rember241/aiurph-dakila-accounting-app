import { isAxiosError } from 'axios'

export const reportDateGuidance =
  'A posted journal has an invalid date. In Journal Entries, select Posted and “Needs date review”, or ask Accounting to check the dates.'

export const reportAmountGuidance =
  'A posted journal has an invalid amount. In Journal Entries, select Posted and “Needs amount review”, or ask Accounting to check the amounts.'

class ReportReview extends Error {}

function guidance(code: unknown) {
  if (code === 'financial_report_date_review') return reportDateGuidance
  if (code === 'financial_report_amount_review') return reportAmountGuidance
  if (code === 'financial_report_closing_review')
    return 'Review posted closing journals involving assets or liabilities before reporting operating results.'
}

export function reportReviewGuidance(error: unknown) {
  if (error instanceof ReportReview) return error.message

  if (isAxiosError<{ code?: string }>(error) && error.response?.status === 409) {
    return guidance(error.response.data?.code)
  }
}

export function isReportDateReview(error: unknown) {
  return reportReviewGuidance(error) === reportDateGuidance
}

// Axios also delivers error responses as blobs when the request expects a file.
// Preserve other conflicts, including stale versions, exactly as received.
export async function rejectReportDownload(error: unknown): Promise<never> {
  if (isAxiosError(error) && error.response?.status === 409 && error.response.data instanceof Blob) {
    const body = await error.response.data.text().then(JSON.parse).catch(() => null)

    const message = guidance(body?.code)

    if (message) throw new ReportReview(message)
  }

  throw error
}

export function retryLedgerRead(failures: number, error: unknown) {
  return !reportReviewGuidance(error) && failures < 3
}
