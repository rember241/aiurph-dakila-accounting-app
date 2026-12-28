import { useState, type ComponentType, type ComponentProps } from 'react'

import { useRouter } from 'next/navigation'

import { Alert, Button, GlobalStyles, Paper, Typography } from '@mui/material'
import { useQuery } from '@tanstack/react-query'

import SpinnerCard from '@components/app/Accounting/SpinnerCard'
import PromptUserCard from '@components/app/Accounting/PromptUserCard'
import ReportHeader from '@components/app/Accounting/ReportHeader'
import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import { ReportRejectionContext } from '@/features/(protected)/accounting/reports/useSubmittedReport'
import { useRecheckReportAccess } from '@/features/(protected)/accounting/reports/useRecheckReportAccess'
import {
  accessDenied,
  reportAccessGuidance,
  retryAuthorizedRead,
  useReportAccess
} from '@/features/(protected)/accounting/reports/useReportAccess'
import { fetchAccountsTree } from '@/features/(protected)/accounting/setup/chart-of-accounts/api/accounts.api'
import type { CompanySettingsRecord } from '@/features/(protected)/settings/model/settings.schema'
import type { AccountTreeResponse } from '@/features/(protected)/accounting/setup/chart-of-accounts/model/accounts.types'

export type ReportProps = {
  companyId: string
  companyName: string
  companySettings?: CompanySettingsRecord
  accountsData: AccountTreeResponse
}

type ScopeProps =
  | { page: ComponentType<ReportProps>; standalone?: false }
  | { page: ComponentType<Pick<ReportProps, 'companyId' | 'companyName'>>; standalone: true }

export function ReportScope(props: ScopeProps) {
  const { company, companyId, scope, checking } = useReportAccess()
  const [rejection, setRejection] = useState<{ scope: string; reason: 'denied' | 'changed' }>()
  const reason = rejection?.scope === scope ? rejection?.reason : undefined

  // A temporary access refresh has no scope. Only reset the recheck latch
  // once a different actor or company has actually been verified.
  if (scope && rejection && rejection.scope !== scope) setRejection(undefined)

  useRecheckReportAccess(!!rejection)

  if (checking) return <SpinnerCard />
  if (!scope || !company) return <Alert severity='error'>{reportAccessGuidance}</Alert>

  return (
    <ReportRejectionContext.Provider
      key={scope}
      value={{ reason, setReason: value => setRejection(value ? { scope, reason: value } : undefined) }}
    >
      {props.standalone ? (
        <props.page companyId={companyId} companyName={company.name} />
      ) : (
        <ReportResources page={props.page} companyId={companyId} companyName={company.name} />
      )}
    </ReportRejectionContext.Provider>
  )
}

export function NoReportAccounts({ description }: { description: string }) {
  const { can } = useCurrentTenantAccess()
  const router = useRouter()

  if (!can(APP_ABILITIES.accountingCreate)) {
    return <Alert severity='info'>No matching posting accounts. Ask Accounting to review the chart of accounts.</Alert>
  }

  return (
    <PromptUserCard
      icon='bx-book'
      mainText='No accounts yet'
      subText={description}
      buttonText='Create Account'
      buttonAction={() => router.push('/accounting/setup/accounts')}
    />
  )
}

function ReportResources({
  page: Page,
  companyId,
  companyName
}: { page: ComponentType<ReportProps>; companyId: string; companyName: string }) {
  const accounts = useQuery({
    queryKey: ['accounts', companyId, 'tree', {}],
    queryFn: ({ signal }) => fetchAccountsTree({}, companyId, signal),
    retry: retryAuthorizedRead,
    staleTime: 10_000
  })

  if (accounts.isLoading) return <SpinnerCard />

  if (accessDenied(accounts.error)) {
    return <Alert severity='error'>{reportAccessGuidance}</Alert>
  }

  if (accounts.isError || !accounts.data) {
    return (
      <Alert severity='error' action={<Button onClick={() => void accounts.refetch()}>Retry</Button>}>
        Could not load accounts for this company.
      </Alert>
    )
  }

  return (
    <Page
      companyId={companyId}
      companyName={companyName}
      accountsData={accounts.data}
    />
  )
}

type ReportState = {
  ready: boolean
  paused: boolean
  error: boolean
  downloadError: boolean
  exporting?: boolean
  staleDownload?: boolean
  review?: string
  denied?: boolean
  data?: unknown
}

export function CurrencyReview({ message }: { message?: string }) {
  if (!message) return null

  return (
    <Alert severity='warning' sx={{ mb: 4, breakInside: 'avoid', '@media print': { color: '#111827' } }}>
      {message}
    </Alert>
  )
}

export function ReportNotice({ report }: { report: ReportState }) {
  if (report.review || report.denied) {
    return (
      <>
        <GlobalStyles styles={{ '@media print': { '.printable-report-frame': { display: 'none !important' } } }} />
        <Alert severity='error'>{report.denied ? reportAccessGuidance : report.review} Printing and export are unavailable.</Alert>
      </>
    )
  }

  if (report.ready) {
    if (report.exporting) {
      return <GlobalStyles styles={{ '@media print': { '.printable-report-frame': { display: 'none !important' } } }} />
    }

    return report.downloadError ? <Alert severity='error'>Download failed. Please try again.</Alert> : null
  }

  return (
    <>
      <GlobalStyles styles={{ '@media print': { '.printable-report-frame': { display: 'none !important' } } }} />
      <Alert severity={report.error ? 'error' : report.paused || report.staleDownload ? 'warning' : 'info'}>
        {report.staleDownload
          ? 'The report changed. Generate it again before downloading.'
          : report.paused
            ? 'Waiting for a connection.'
            : report.error
              ? 'Report generation failed. Check the filters and generate again.'
              : 'Generating report…'}
        {report.data != null &&
          ' Showing the last successful result. It may be stale. Printing and export are unavailable.'}
      </Alert>
    </>
  )
}

export function AppliedHeader({ ready, ...props }: ComponentProps<typeof ReportHeader> & { ready: boolean }) {
  if (ready) return <ReportHeader {...props} />

  return (
    <Paper variant='outlined' sx={{ p: 5, borderRadius: 3 }}>
      <Typography variant='h5'>{props.reportType}</Typography>
      <Typography variant='subtitle2'>{`${props.companyName} · ${props.dateText}`}</Typography>
    </Paper>
  )
}
