'use client'

import { useEffect, useRef, useState, type FormEvent } from 'react'

import { Alert, Box, Button, Grid, LinearProgress, Paper, Stack, Typography } from '@mui/material'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { ZodError } from 'zod'

import CustomPageHeader from '@components/app/CustomPageHeader'
import CustomTextField from '@core/components/mui/TextField'
import {
  fetchProfile,
  profileKey,
  updateProfile,
  type CompanyDraft,
  type CompanyField,
  type CompanyProfile
} from '@/features/(protected)/company/company-settings'
import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import { AUTH_QUERY_KEYS, useMeQuery } from '@/features/auth/api/auth.queries'
import type { MeResponse } from '@/features/auth/model/auth.schema'
import type { AccountingIdentity } from '@/lib/axios/accounting-session'

const fields = [
  { key: 'name', label: 'Company name', type: 'text' },
  { key: 'display_name', label: 'Display name', type: 'text' },
  { key: 'email', label: 'Email', type: 'email' },
  { key: 'phone', label: 'Phone', type: 'tel' },
  { key: 'address', label: 'Address', type: 'text' }
] as const

function Detail({ label, value }: { label: string; value: string | null }) {
  return (
    <Box>
      <Typography variant='body2' color='text.secondary'>{label}</Typography>
      <Typography sx={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' }}>{value || 'Not provided'}</Typography>
    </Box>
  )
}

export function ProfileFields({ profile, draft, errors, onChange, saving }: {
  profile: CompanyProfile
  draft: CompanyDraft
  errors: CompanyDraft
  onChange: (key: CompanyField, value: string) => void
  saving: boolean
}) {
  return (
    <Grid container spacing={5}>
      {fields.map(({ key, label, type }) => (
        <Grid key={key} size={{ xs: 12, sm: key === 'address' ? 12 : 6 }}>
          {profile.can_edit ? (
            <CustomTextField
              fullWidth
              size='medium'
              sx={{
                '& .MuiInputBase-root:not(.Mui-error):not(.Mui-focused)': { borderColor: 'text.secondary' },
                '& .MuiFormHelperText-root.Mui-error, & .MuiInputLabel-root.Mui-error': {
                  color: 'light-dark(#b3261e, #ffb4ab)'
                }
              }}
              name={key}
              label={label}
              type={type}
              required={key === 'name'}
              multiline={key === 'address'}
              minRows={key === 'address' ? 3 : undefined}
              value={draft[key] ?? profile[key] ?? ''}
              onChange={event => onChange(key, event.target.value)}
              slotProps={{ input: { readOnly: saving } }}
              error={!!errors[key]}
              helperText={errors[key]}
            />
          ) : <Detail label={label} value={profile[key]} />}
        </Grid>
      ))}
      <Grid size={12}>
        <Detail label='Time zone' value={profile.timezone} />
      </Grid>
    </Grid>
  )
}

function ProfileForm({ identity, profile, reload }: {
  identity: AccountingIdentity
  profile: CompanyProfile
  reload: () => void
}) {
  const client = useQueryClient()
  const [draft, setDraft] = useState<CompanyDraft>({})
  const [errors, setErrors] = useState<CompanyDraft>({})
  const form = useRef<HTMLFormElement>(null)
  const focusInvalid = useRef(false)

  useEffect(() => {
    if (!focusInvalid.current) return
    focusInvalid.current = false
    form.current?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
  }, [errors])

  const save = useMutation({
    mutationFn: (changes: CompanyDraft) => updateProfile(identity, profile, changes),
    retry: false,
    networkMode: 'always',
    onSuccess: saved => {
      client.setQueryData(profileKey(identity), saved)
      client.setQueryData<MeResponse>(AUTH_QUERY_KEYS.me, previous => {
        const user = previous?.user

        if (user?.id !== identity.actorId || user.company?.id !== saved.id) return previous

        return { user: { ...user, company: { ...user.company, name: saved.name } } }
      })
      void client.invalidateQueries({ queryKey: AUTH_QUERY_KEYS.me })
      setDraft({})
      setErrors({})
    }
  })

  const dirty = Object.keys(draft).length > 0
  const status = isAxiosError(save.error) ? save.error.response?.status : null
  const conflict = status === 409 || status === 403

  function change(key: CompanyField, value: string) {
    const next = { ...draft, [key]: value }

    if (value === (profile[key] ?? '')) delete next[key]
    setDraft(next)
    setErrors({ ...errors, [key]: undefined })
    if (!conflict) save.reset()
  }

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (!profile.can_edit || !dirty || save.isPending || conflict) return

    save.mutate(draft, {
      onError: error => {
        const validation = error instanceof ZodError ? error.flatten().fieldErrors
          : isAxiosError(error) && error.response?.status === 422 ? error.response.data?.errors : undefined

        const invalid: CompanyDraft = {}

        for (const { key } of fields) {
          const message = validation?.[key]?.[0]

          if (typeof message === 'string') invalid[key] = message
        }

        focusInvalid.current = true
        setErrors(invalid)
      }
    })
  }

  return (
    <Paper sx={{ maxWidth: 820, p: { xs: 4, sm: 6 } }}>
      <Stack component='form' ref={form} noValidate onSubmit={submit} spacing={5} aria-label='Company details'>
        <Typography variant='body2' color='text.secondary'>
          {profile.can_edit
            ? 'The company name appears on financial reports. Contact details and display name are optional.'
            : 'Only the company owner can edit these details.'}
        </Typography>
        <ProfileFields profile={profile} draft={draft} errors={errors} onChange={change} saving={save.isPending} />
        {save.isSuccess && <Alert severity='success' role='status'>Company settings saved.</Alert>}
        {save.isError && (
          <Alert severity='error'>
            {status === 409 ? 'Company details changed since you opened this form. Reload to discard your edits and review the latest details.'
              : status === 403 ? 'Editing is no longer available. Reload to check your access.'
              : Object.values(errors).some(Boolean) ? 'Check the highlighted fields.'
              : 'Could not confirm your changes. Your edits are still here. Please try again.'}
          </Alert>
        )}
        {profile.can_edit && (
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={3} sx={{ '& button': { minHeight: 44 } }}>
            {conflict ? <Button autoFocus variant='contained' onClick={reload}>Reload company details</Button> : (
              <>
                <Button type='submit' variant='contained' loading={save.isPending} disabled={!dirty}>Save changes</Button>
                <Button
                  variant='outlined'
                  disabled={save.isPending || !dirty}
                  onClick={() => { setDraft({}); setErrors({}); save.reset() }}
                >
                  Cancel
                </Button>
              </>
            )}
          </Stack>
        )}
      </Stack>
    </Paper>
  )
}

function CurrentProfile({ identity }: { identity: AccountingIdentity }) {
  const restoring = useRef(false)
  const region = useRef<HTMLDivElement>(null)

  const query = useQuery({
    queryKey: profileKey(identity),
    queryFn: ({ signal }) => fetchProfile(identity, signal),
    gcTime: 0,
    retry: false,

    // Never silently rebase unsaved edits onto a newer version.
    refetchOnWindowFocus: false,
    refetchOnReconnect: false
  })

  useEffect(() => {
    if (!restoring.current || query.isFetching) return
    restoring.current = false
    const root = region.current

    if (root) (root.querySelector<HTMLElement>('input, button') ?? root).focus()
  }, [query.isFetching])

  function reload() {
    restoring.current = true
    void query.refetch()
  }

  if (query.isFetching) return <LinearProgress aria-label='Loading company settings' />

  return (
    <div ref={region} tabIndex={-1}>
      {query.isSuccess ? <ProfileForm identity={identity} profile={query.data} reload={reload} /> : (
        <Alert severity='error' action={<Button color='inherit' onClick={reload}>Retry</Button>}>
          Could not load company settings. Check your connection and access.
        </Alert>
      )}
    </div>
  )
}

export default function CompanySettingsPage() {
  const user = useMeQuery().data?.user
  const access = useCurrentTenantAccess()
  const companyId = user?.company?.id

  return (
    <>
      <CustomPageHeader title='Company Settings' />
      {user && companyId && access.tenantId === companyId && access.can(APP_ABILITIES.accountingRead)
        ? <CurrentProfile key={`${companyId}:${user.id}`} identity={{ companyId, actorId: user.id }} />
        : <Alert severity='warning'>Accounting read access is required to view this company.</Alert>}
    </>
  )
}
