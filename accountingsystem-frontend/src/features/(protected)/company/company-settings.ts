import { z } from 'zod'

import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'
import { browserSession, type AccountingIdentity } from '@/lib/axios/accounting-session'
import { companyRequest } from '@/lib/axios/company-request'
import { zUuid } from '@/lib/schemas/uuid'

const endpoint = '/api/v1/settings/company'

const profileSchema = z.object({
  id: zUuid(),
  name: z.string().min(1),
  display_name: z.string().nullable(),
  email: z.string().nullable(),
  phone: z.string().nullable(),
  address: z.string().nullable(),
  timezone: z.string().min(1),
  version: z.string().regex(/^[a-f0-9]{64}$/),
  can_edit: z.boolean()
})

export type CompanyProfile = z.infer<typeof profileSchema>

const text = (limit: number) => z.string().trim().refine(value => Array.from(value).length <= limit, {
  message: `Use at most ${limit} characters.`
})

const nullable = (value: string) => value || null

export const companyChanges = z.strictObject({
  name: text(160).min(1, 'Enter a company name.'),
  display_name: text(160).transform(nullable),
  email: text(120).refine(value => !value || z.email().safeParse(value).success, 'Enter a valid email address.').transform(nullable),
  phone: text(40).regex(/^[0-9+(). -]*$/, 'Use numbers, spaces, +, parentheses, periods or hyphens.').transform(nullable),
  address: text(500).transform(nullable)
}).partial()

export type CompanyDraft = z.input<typeof companyChanges>
export type CompanyField = keyof CompanyDraft

export function profileKey({ companyId, actorId }: AccountingIdentity) {
  return ['company-settings', companyId, actorId] as const
}

function scopedRequest({ actorId, companyId }: AccountingIdentity, signal?: AbortSignal) {
  const session = browserSession()

  if (!session || session.blocked || session.actorId !== actorId || session.companyId !== companyId) {
    throw new Error('Reload to verify your company and account.')
  }

  return companyRequest(companyId, signal)
}

function parseProfile(response: unknown, companyId: string) {
  const { data } = z.object({ data: profileSchema }).parse(response)

  if (data.id !== companyId) throw new Error('Company mismatch.')

  return data
}

export async function fetchProfile(identity: AccountingIdentity, signal?: AbortSignal) {
  const response = await laravelBrowserClient.get(endpoint, scopedRequest(identity, signal))

  return parseProfile(response.data, identity.companyId)
}

export async function updateProfile(identity: AccountingIdentity, profile: CompanyProfile, draft: CompanyDraft) {
  if (!profile.can_edit || profile.id !== identity.companyId) throw new Error('Company edit unavailable.')

  const { headers } = scopedRequest(identity)
  const changes = companyChanges.parse(draft)

  if (!Object.keys(changes).length) throw new Error('No changes to save.')

  const response = await laravelBrowserClient.patch(endpoint, changes, {
    headers: { ...headers, 'X-Company-Version': profile.version }
  })

  return parseProfile(response.data, identity.companyId)
}
