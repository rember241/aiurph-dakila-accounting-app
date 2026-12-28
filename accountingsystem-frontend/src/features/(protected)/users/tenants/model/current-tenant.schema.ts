import { zUuid } from '@/lib/schemas/uuid'

export const CURRENT_TENANT_COOKIE = 'current_tenant_id'
export const CURRENT_TENANT_COOKIE_MAX_AGE = 60 * 60 * 8

export const currentTenantIdSchema = zUuid()

export function parseCurrentTenantId(value: unknown) {
  const parsed = currentTenantIdSchema.safeParse(value)

  return parsed.success ? parsed.data : null
}
