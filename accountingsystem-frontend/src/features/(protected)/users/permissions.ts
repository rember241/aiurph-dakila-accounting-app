export const PERMISSION_KEYS = ['read', 'write', 'create', 'delete'] as const

export type PermissionKey = (typeof PERMISSION_KEYS)[number]

export const PERMISSION_LABELS: Record<PermissionKey, string> = {
  read: 'View',
  write: 'Edit',
  create: 'Add',
  delete: 'Delete'
}
