'use client'

import { useState } from 'react'

import { Alert, Autocomplete, Button, LinearProgress, Paper, Stack, TextField, Typography } from '@mui/material'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { z } from 'zod'

import CustomPageHeader from '@components/app/CustomPageHeader'
import { useAccountsTreeQuery } from '@/features/(protected)/accounting/setup/chart-of-accounts/api/accounts.queries'
import { setupRequest, useSetupReadCompanyId } from '@/features/(protected)/accounting/setup/setup-company'
import { useCurrentTenantAccess } from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { APP_ABILITIES } from '@/features/auth/access/model/access.schema'
import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'
import { groupAccounts } from '@/utils/journal-entries/groupAccounts'

const endpoint = '/api/v1/accounting/settings/defaults'
const accountId = z.string().uuid().nullable()

const defaults = z.object({
  accounts_receivable_account_id: accountId,
  sales_income_account_id: accountId,
  inventory_asset_account_id: accountId,
  cogs_account_id: accountId,
  sales_tax_payable_account_id: accountId,
  review_required: z.array(z.string()).optional()
})

const fields = [
  ['accounts_receivable_account_id', 'Accounts receivable', 'asset'],
  ['sales_income_account_id', 'Sales income', 'revenue'],
  ['inventory_asset_account_id', 'Inventory asset', 'asset'],
  ['cogs_account_id', 'Cost of goods sold', 'expense'],
  ['sales_tax_payable_account_id', 'Sales tax payable', 'liability']
] as const

type Changes = Partial<Pick<z.infer<typeof defaults>, (typeof fields)[number][0]>>

export function AccountingDefaultsPage() {
  const companyId = useSetupReadCompanyId([APP_ABILITIES.accountingRead])
  const editable = useCurrentTenantAccess().can(APP_ABILITIES.accountingWrite)

  if (!companyId) return <Alert severity='info'>Accounting read access is required.</Alert>

  return <CompanyDefaults key={`${companyId}:${editable}`} companyId={companyId} editable={editable} />
}

function CompanyDefaults({ companyId, editable }: { companyId: string; editable: boolean }) {
  const client = useQueryClient()
  const queryKey = ['accounting-defaults', companyId]
  const accounts = useAccountsTreeQuery()
  const [edits, setEdits] = useState<Changes>({})

  const current = useQuery({
    queryKey,
    queryFn: async ({ signal }) => {
      const response = await laravelBrowserClient.get(endpoint, setupRequest(companyId, signal))

      return defaults.parse(response.data.data)
    },
    retry: false
  })

  const save = useMutation({
    mutationFn: async (changes: Changes) => {
      await client.cancelQueries({ queryKey })
      const response = await laravelBrowserClient.patch(endpoint, changes, setupRequest(companyId))

      return defaults.parse(response.data.data)
    },
    retry: false,
    networkMode: 'always',
    onSuccess: result => {
      client.setQueryData(queryKey, result)
      setEdits({})
    }
  })

  if (accounts.isError || current.isError) {
    return (
      <Alert severity='error' action={<Button color='inherit' onClick={() => {
        void accounts.refetch()
        void current.refetch()
      }}>Retry</Button>}>
        Unable to load the company’s posting accounts.
      </Alert>
    )
  }

  if (!accounts.data || !current.data) return <LinearProgress aria-label='Loading accounting defaults' />
  const saved = current.data
  const posting = groupAccounts(accounts.data.data)
  const values = { ...saved, ...edits }
  const dirty = Object.keys(edits).length > 0

  return (
    <Stack gap={4}>
      <CustomPageHeader
        title='Accounting Defaults'
        description='Review the posting accounts assigned to this company. Changes leave existing journal entries intact.'
      />
      <Paper
        component='form'
        sx={{ p: { xs: 4, sm: 6 }, maxWidth: 760 }}
        onSubmit={event => {
          event.preventDefault()
          if (editable && dirty && !save.isPending) save.mutate(edits)
        }}
      >
        <Stack spacing={5}>
          {fields.map(([key, label, type]) => {
            const options = posting.filter(account => account.type === type && account.status === 'active')
            const selected = options.find(account => account.id === values[key]) ?? null
            const review = (values[key] && !selected) || (!(key in edits) && saved.review_required?.includes(key))

            if (!editable) {
              return (
                <Stack key={key} spacing={1} sx={{ overflowWrap: 'anywhere' }}>
                  <Typography variant='body2' color='text.secondary'>{label}</Typography>
                  <Typography>
                    {review ? 'Assignment needs review' : selected ? `${selected.code} · ${selected.name}` : 'Unassigned'}
                  </Typography>
                </Stack>
              )
            }

            return (
              <Autocomplete
                key={key}
                options={options}
                value={selected}
                disabled={save.isPending}
                getOptionLabel={account => `${account.code} · ${account.name}`}
                isOptionEqualToValue={(a, b) => a.id === b.id}
                onChange={(_, account) => {
                  save.reset()
                  setEdits(previous => ({ ...previous, [key]: account?.id ?? null }))
                }}
                renderInput={props => (
                  <TextField
                    {...props}
                    label={label}
                    placeholder='Unassigned'
                    error={!!review}
                    helperText={review ? 'Review the existing assignment. Select an active posting account to replace it.' : undefined}
                  />
                )}
              />
            )
          })}
          {save.isError && <Alert severity='error'>Unable to save. Check the selected accounts and your access.</Alert>}
          {save.isSuccess && <Alert severity='success'>Accounting defaults saved.</Alert>}
          {editable && (
            <Stack direction='row' justifyContent='flex-end' gap={2} flexWrap='wrap'>
              <Button disabled={!dirty || save.isPending} onClick={() => {
                setEdits({})
                save.reset()
              }}>Discard changes</Button>
              <Button type='submit' variant='contained' disabled={!dirty || save.isPending}>
                {save.isPending ? 'Saving…' : 'Save changes'}
              </Button>
            </Stack>
          )}
        </Stack>
      </Paper>
    </Stack>
  )
}
