import { PERMISSION_KEYS, type PermissionKey } from '@/features/(protected)/users/permissions'
import type { RoleAccessLevel } from './roles.types'

export const ROLE_PERMISSION_SCOPES = ['all', 'page'] as const
export type RolePermissionScope = (typeof ROLE_PERMISSION_SCOPES)[number]
export type RoleModulePermissions = Record<string, PermissionKey[]>

type RolePermissionModule = {
  key: string
  label: string
  description: string
  actions: { key: PermissionKey; label: string; description: string }[]
}

export const ROLE_PERMISSION_MODULES: RolePermissionModule[] = [
  {
    key: 'accounting',
    label: 'Accounting',
    description: 'Accounts, funds, taxes, reports and company details',
    actions: [
      { key: 'read', label: 'View', description: 'View accounting, reports and Company Settings' },
      { key: 'create', label: 'Add New', description: 'Create accounting records' },
      { key: 'write', label: 'Edit', description: 'Update accounting records. Only the owner can edit company details.' },
      { key: 'delete', label: 'Delete', description: 'Remove unused accounting records when allowed' }
    ]
  },
  {
    key: 'journal',
    label: 'Journal Entries',
    description: 'Work with accounting entries and drafts',
    actions: [
      { key: 'read', label: 'View', description: 'See journal entries and entry details' },
      { key: 'create', label: 'Add New', description: 'Create new journal entries' },
      { key: 'write', label: 'Edit, Post & Void', description: 'Update drafts, post entries and void entries when allowed' }
    ]
  },
  {
    key: 'period',
    label: 'Period Management',
    description: 'Manage fiscal years and period status',
    actions: [
      { key: 'read', label: 'View', description: 'See fiscal years and accounting periods' },
      { key: 'create', label: 'Add Fiscal Year', description: 'Create new fiscal years' },
      { key: 'write', label: 'Edit & Change Status', description: 'Update fiscal years and change period status' },
      { key: 'delete', label: 'Delete', description: 'Remove fiscal years when allowed' }
    ]
  },
  {
    key: 'roles',
    label: 'Roles',
    description: 'Manage role profiles and access rules',
    actions: [
      { key: 'read', label: 'View', description: 'See role profiles and permission settings' },
      { key: 'create', label: 'Add New', description: 'Create new role profiles' },
      { key: 'write', label: 'Edit & Change Status', description: 'Update role details and enable or disable roles' },
      { key: 'delete', label: 'Delete', description: 'Remove roles when allowed' }
    ]
  }
]

const templates: Record<string, { label: string; modules: string[] }> = {
  SYSTEM_ADMIN: { label: 'System Admin', modules: ROLE_PERMISSION_MODULES.map(module => module.key) },
  FINANCE_MANAGER: { label: 'Finance Manager', modules: ['accounting', 'journal', 'period'] },
  ACCOUNTANT: { label: 'Accountant', modules: ['accounting', 'journal', 'period'] },
  TREASURY_ANALYST: { label: 'Treasury Analyst', modules: ['period'] },
  INTERNAL_AUDITOR: { label: 'Internal Auditor', modules: ['accounting', 'journal'] },
  AP_SPECIALIST: { label: 'AP Specialist', modules: ['accounting'] },
  AR_SPECIALIST: { label: 'AR Specialist', modules: ['accounting'] },
  OPS_VIEWER: { label: 'Operations Viewer', modules: [] }
}

export function getEditableRoleActionKeysByAccessLevel(moduleKey: string, accessLevel: RoleAccessLevel) {
  const actions = ROLE_PERMISSION_MODULES.find(module => module.key === moduleKey)?.actions ?? []

  return actions.filter(action => accessLevel === 'write' || action.key === 'read').map(action => action.key)
}

export function createEmptyRoleModulePermissions(): RoleModulePermissions {
  return Object.fromEntries(ROLE_PERMISSION_MODULES.map(module => [module.key, []]))
}

export function flattenRolePermissions(modulePermissions: RoleModulePermissions): PermissionKey[] {
  return PERMISSION_KEYS.filter(key => ROLE_PERMISSION_MODULES.some(module => modulePermissions[module.key]?.includes(key)))
}

// Scope describes where permissions apply, never which verbs the role has.
export function normalizeRoleGrants(selected: RoleModulePermissions, accessLevel: RoleAccessLevel) {
  const modulePermissions = createEmptyRoleModulePermissions()

  for (const { key } of ROLE_PERMISSION_MODULES) {
    const allowed = getEditableRoleActionKeysByAccessLevel(key, accessLevel)

    modulePermissions[key] = allowed.filter(action => selected[key]?.includes(action))
  }

  return { modulePermissions, permissions: flattenRolePermissions(modulePermissions) }
}

export function getRoleAccessPreset(roleKey: string, accessLevel: RoleAccessLevel) {
  const key = roleKey.trim().toUpperCase()
  const template = templates[key]
  const permissionScope: RolePermissionScope = key === 'SYSTEM_ADMIN' ? 'all' : 'page'

  const selected = createEmptyRoleModulePermissions()

  for (const moduleKey of template?.modules ?? ['accounting']) {
    selected[moduleKey] = getEditableRoleActionKeysByAccessLevel(moduleKey, accessLevel)
  }

  return {
    permissionScope,
    ...normalizeRoleGrants(selected, accessLevel),
    templateLabel: `${template?.label ?? 'Custom'} Template`,
    isKnownTemplate: Boolean(template)
  }
}
