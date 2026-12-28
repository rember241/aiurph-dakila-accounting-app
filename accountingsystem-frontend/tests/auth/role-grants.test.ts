import assert from 'node:assert/strict'
import test from 'node:test'

import { fetchRoles, updateRole } from '@/features/(protected)/users/roles/api/roles.api'
import { normalizeRoleGrants } from '@/features/(protected)/users/roles/model/role-access-control'
import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'

test('a global Accountant description edit preserves restricted verbs, scope and organization', async t => {
  const original = laravelBrowserClient.defaults.adapter

  const stored = {
    id: '2217a981-c736-4095-a2ce-b3055ac98240',
    tenant_id: 'd30e639c-c2d5-40a6-82ef-35c326d12991',
    key: 'accountant', name: 'Accountant', department: 'Finance',
    status: 'active', access_level: 'write', permission_scope: 'global',
    module_permissions: { accounting: ['read', 'write'], journal: ['read', 'create'] },
    description: 'Original description', created_at: '2026-01-01', updated_at: '2026-01-01'
  }

  t.after(() => { laravelBrowserClient.defaults.adapter = original })

  laravelBrowserClient.defaults.adapter = async config => {
    const response = { config, status: 200, statusText: 'OK', headers: {} }

    if (config.method === 'get') return { ...response, data: { data: [stored], page: 1, perPage: 100, total: 1 } }
    const changes = JSON.parse(config.data)

    assert.equal(config.method, 'put')
    assert.deepEqual(changes, { description: 'Updated description' })

    return { ...response, data: { data: { ...stored, ...changes } } }
  }

  const [role] = await fetchRoles({})
  const grants = normalizeRoleGrants(role.modulePermissions, role.accessLevel)
  const saved = await updateRole(role, { ...role, ...grants, description: 'Updated description' })

  assert.equal(saved.rawPermissionScope, 'global')
  assert.equal(saved.description, 'Updated description')
  assert.deepEqual(saved.modulePermissions, { ...stored.module_permissions, roles: [], period: [] })
  assert.equal(saved.permissions.includes('delete'), false)
  assert.deepEqual(normalizeRoleGrants(role.modulePermissions, 'read').modulePermissions, {
    accounting: ['read'], journal: ['read'], period: [], roles: []
  })
})
