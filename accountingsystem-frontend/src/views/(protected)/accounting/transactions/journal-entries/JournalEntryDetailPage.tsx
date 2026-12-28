'use client'

import Link from 'next/link'

import { useQuery } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import Alert from '@mui/material/Alert'
import Button from '@mui/material/Button'
import Card from '@mui/material/Card'
import CardContent from '@mui/material/CardContent'
import Stack from '@mui/material/Stack'
import Typography from '@mui/material/Typography'

import CustomPageHeader from '@/components/app/CustomPageHeader'
import { fetchJournalEntry } from '@/features/(protected)/accounting/transactions/journal-entries/api/journal-entries.api'
import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import JournalEntryLines from './components/JournalEntryLines'

export default function JournalEntryDetailPage({ id }: { id: string }) {
  const { can, tenantId, isLoading } = useCurrentTenantAccess()

  if (isLoading) return <Typography role='status'>Checking journal access…</Typography>

  if (!tenantId || !can(APP_ABILITIES.journalRead)) {
    return <Alert severity='info'>Journal entries are unavailable with your current company access.</Alert>
  }

  return <JournalEntryDetail id={id} tenantId={tenantId} key={tenantId} />
}

function JournalEntryDetail({ id, tenantId }: { id: string; tenantId: string }) {
  const entry = useQuery({
    queryKey: ['journalEntries', tenantId, 'detail', id],
    queryFn: ({ signal }) => fetchJournalEntry(id, tenantId, signal),
    retry: false
  })

  const details = entry.isSuccess && !entry.isPaused ? entry.data : undefined
  const isUnavailable = isAxiosError(entry.error) && [403, 404].includes(entry.error.response?.status ?? 0)

  return (
    <>
      <CustomPageHeader
        title={
          details ? `Journal ${details.prefix}-${String(details.journalNumber).padStart(4, '0')}` : 'Journal Entry'
        }
        description={details ? `${details.date ?? 'Unknown date'} · ${details.type} · ${details.status}` : undefined}
      >
        <Button component={Link} href='/accounting/transactions/journal-entries' variant='outlined'>
          All journal entries
        </Button>
      </CustomPageHeader>
      <Card>
        <CardContent>
          <Stack spacing={2}>
            {entry.isPending && !entry.isPaused && <Typography role='status'>Loading journal entry…</Typography>}
            {(entry.isError || entry.isPaused) && (
              <Alert
                severity='error'
                action={
                  !isUnavailable && (
                    <Button color='inherit' onClick={() => void entry.refetch()}>
                      Retry
                    </Button>
                  )
                }
              >
                {isUnavailable
                  ? 'This journal is unavailable in the current company.'
                  : 'Could not load the journal entry.'}
              </Alert>
            )}
            {details && (
              <>
                {details.dateReviewRequired && <Alert severity='warning'>Review the original journal date before making changes.</Alert>}
                {details.sourceLinked && (
                  <Alert severity='info'>Make corrections through the original transaction.</Alert>
                )}
                {details.referenceNumber && <Typography>Reference {details.referenceNumber}</Typography>}
                {details.note && <Typography>{details.note}</Typography>}
                <JournalEntryLines entry={details} />
              </>
            )}
          </Stack>
        </CardContent>
      </Card>
    </>
  )
}
