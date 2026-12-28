import type { z } from 'zod'

import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'

import { normalizeRoleGrants } from '@/features/(protected)/users/roles/model/role-access-control'
import {
  roleFormSchema,
  roleListQuerySchema,
  roleResponseSchema,
  rolesResponseSchema,
  roleStatsResponseSchema
} from '@/features/(protected)/users/roles/model/roles.schema'

import type { roleApiRecordSchema } from '@/features/(protected)/users/roles/model/roles.schema'
import type {
  RoleApiFieldErrors,
  RoleQuery,
  RoleRecord,
  RoleStats
} from '@/features/(protected)/users/roles/model/roles.types'

type RoleApiRecord = z.output<typeof roleApiRecordSchema>

export class RoleApiError extends Error {
  readonly status: number
  readonly fieldErrors: RoleApiFieldErrors | null

  constructor(message: string, status: number, fieldErrors: RoleApiFieldErrors | null = null) {
    super(message)
    this.name = 'RoleApiError'
    this.status = status
    this.fieldErrors = fieldErrors
  }
}

/**
 * Converts the table filter status into the backend's active/inactive wording.
 */
function toApiStatus(status: RoleQuery['status']) {
  if (!status) return undefined

  return status === 'enabled' ? 'active' : 'inactive'
}

/**
 * Normalizes backend role status values for the UI.
 */
function toUiStatus(status: RoleApiRecord['status']): RoleRecord['status'] {
  return status === 'active' ? 'enabled' : 'disabled'
}

/**
 * Maps the backend scope enum into the simpler scope language used in the role
 * editor.
 */
function toUiPermissionScope(scope: RoleApiRecord['permission_scope']): RoleRecord['permissionScope'] {
  return scope === 'global' ? 'all' : 'page'
}

/**
 * Converts the editor's scope choice back into the backend enum.
 */
function toApiPermissionScope(
  scope: RoleRecord['permissionScope'],
  rawScope: RoleRecord['rawPermissionScope'] | null = null
): 'global' | 'department' | 'own' {
  // The current backend does not expose a dedicated "per-page" scope enum.
  // Preserve legacy own-scope roles until the UI exposes a dedicated editor.
  if (scope === 'all') {
    return 'global'
  }

  return rawScope === 'own' ? 'own' : 'department'
}

function toUiRoleKey(key: string) {
  return key.trim().replace(/-/g, '_').toUpperCase()
}

function toApiRoleKey(key: string) {
  return key.trim().toLowerCase()
}

/**
 * Builds the role view model used by the roles page and editor.
 */
function mapApiRoleToRoleRecord(role: RoleApiRecord): RoleRecord {
  // Keep exact stored verbs: write alone does not imply create or delete.
  const grants = normalizeRoleGrants(role.module_permissions, role.access_level)

  return {
    id: role.id,
    tenantId: role.tenant_id,
    systemGenerated: role.system_generated,
    roleType: role.role_type,
    isAdminRole: role.is_admin_role,
    canEdit: role.can_edit,
    canDelete: role.can_delete,
    canDeactivate: role.can_deactivate,
    name: role.name,
    key: toUiRoleKey(role.key),
    department: role.org_unit?.name ?? role.department ?? null,
    orgUnit: role.org_unit
      ? {
          id: role.org_unit.id,
          companyId: role.org_unit.company_id,
          parentId: role.org_unit.parent_org_unit_id,
          type: role.org_unit.type,
          name: role.org_unit.name,
          status: role.org_unit.status,
          isRoot: role.org_unit.is_root
        }
      : null,
    status: toUiStatus(role.status),
    accessLevel: role.access_level,
    permissionScope: toUiPermissionScope(role.permission_scope),
    rawPermissionScope: role.permission_scope,
    ...grants,
    description: role.description ?? '',
    membersCount: role.members_count ?? 0,
    createdAt: role.created_at,
    lastUpdated: role.updated_at
  }
}

/**
 * Send only the modules and actions offered by the Free editor.
 */
function buildRoleModulePermissions(values: z.output<typeof roleFormSchema>) {
  const { modulePermissions } = normalizeRoleGrants(values.modulePermissions, values.accessLevel)

  return Object.fromEntries(Object.entries(modulePermissions).filter(([, actions]) => actions.length))
}

/**
 * Converts role-form values into the backend payload shape.
 */
function buildRolePayload(values: unknown, role: RoleRecord | null = null) {
  const parsed = roleFormSchema.parse(values)

  return {
    key: toApiRoleKey(parsed.key),
    name: parsed.name.trim(),
    status: parsed.status === 'enabled' ? 'active' : 'inactive',
    access_level: parsed.accessLevel,
    permission_scope: toApiPermissionScope(parsed.permissionScope, role?.rawPermissionScope ?? null),
    module_permissions: buildRoleModulePermissions(parsed),
    description: parsed.description.trim() || null
  }
}

/**
 * Converts the roles page query state into Laravel query parameters.
 */
function toParams(query: RoleQuery) {
  const parsed = roleListQuerySchema.parse(query)
  const params = new URLSearchParams()

  if (parsed.q) params.set('q', parsed.q)
  if (parsed.orgUnitId) params.set('org_unit_id', parsed.orgUnitId)

  if (parsed.status) params.set('status', toApiStatus(parsed.status) ?? '')
  params.set('page', String((parsed.page ?? 0) + 1))
  params.set('perPage', String(parsed.perPage ?? 100))

  if (parsed.sortField) params.set('sortField', parsed.sortField)
  if (parsed.sortDir) params.set('sortDir', parsed.sortDir)

  return params
}

/**
 * Loads the company role register.
 */
export async function fetchRoles(query: RoleQuery): Promise<RoleRecord[]> {
  const params = toParams(query)

  const res = await laravelBrowserClient.get('/api/v1/roles', { params: Object.fromEntries(params) })

  const payload = rolesResponseSchema.parse(res.data)

  return payload.data.map(mapApiRoleToRoleRecord)
}

/**
 * Loads the summary cards shown above the roles table.
 */
export async function fetchRoleStats(): Promise<RoleStats> {
  const res = await laravelBrowserClient.get('/api/v1/roles/stats')

  const payload = roleStatsResponseSchema.parse(res.data)

  return payload.data
}

/**
 * Creates a new role.
 */
export async function createRole(input: unknown): Promise<RoleRecord> {
  const payload = buildRolePayload(input)

  const res = await laravelBrowserClient.post('/api/v1/roles', payload)

  const response = roleResponseSchema.parse(res.data)

  return mapApiRoleToRoleRecord(response.data)
}

/**
 * Updates an existing role using its current backend-aware metadata.
 */
export async function updateRole(role: RoleRecord, input: unknown): Promise<RoleRecord> {
  const next = buildRolePayload(input, role)

  // Laravel accepts partial updates. A description edit must not rewrite
  // assignments or grants (including a concurrent change by another admin).
  const previous = {
    key: toApiRoleKey(role.key),
    name: role.name,
    status: role.status === 'enabled' ? 'active' : 'inactive',
    access_level: role.accessLevel,
    permission_scope: role.rawPermissionScope,
    module_permissions: buildRoleModulePermissions(role),
    description: role.description || null
  }

  const payload = Object.fromEntries(
    Object.entries(next).filter(([key, value]) => JSON.stringify(value) !== JSON.stringify(previous[key as keyof typeof previous]))
  )

  const res = await laravelBrowserClient.put(`/api/v1/roles/${role.id}`, payload)

  const response = roleResponseSchema.parse(res.data)

  return mapApiRoleToRoleRecord(response.data)
}

/**
 * Activates or deactivates a role without reopening the editor.
 */
export async function transitionRoleStatus(roleId: string, status: RoleRecord['status']): Promise<RoleRecord> {
  const res = await laravelBrowserClient.patch(`/api/v1/roles/${roleId}/status`, {
    status: status === 'enabled' ? 'active' : 'inactive'
  })

  const response = roleResponseSchema.parse(res.data)

  return mapApiRoleToRoleRecord(response.data)
}

/**
 * Permanently removes a role when the backend allows it.
 */
export async function deleteRole(roleId: string): Promise<void> {
  await laravelBrowserClient.delete(`/api/v1/roles/${roleId}`)
}
