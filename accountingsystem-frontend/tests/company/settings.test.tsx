import assert from 'node:assert/strict'
import test from 'node:test'

import { QueryClient } from '@tanstack/react-query'
import { AxiosError } from 'axios'
import { renderToStaticMarkup } from 'react-dom/server'

import { filterHorizontalMenuByAccess, filterVerticalMenuByAccess } from '@/data/navigation/filterMenuByAccess'
import horizontalMenu from '@/data/navigation/horizontalMenuData'
import verticalMenu from '@/data/navigation/verticalMenuData'
import {
  companyChanges,
  fetchProfile,
  profileKey,
  updateProfile,
  type CompanyProfile
} from '@/features/(protected)/company/company-settings'
import { createEmptyCurrentTenantAccessState, hasCurrentTenantAbility } from '@/features/auth/access/model/access.schema'
import { handleNavSearchRoute } from '@/features/navigation/server/nav-search-route'
import { bindAccountingSession } from '@/lib/axios/accounting-session'
import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'
import { ProfileFields } from '@/views/(protected)/company/CompanySettingsPage'

const profile: CompanyProfile = {
  id: '8d5e8894-740c-42a0-8f1a-194a3c46388e',
  name: 'Example Cooperative',
  display_name: null,
  email: null,
  phone: null,
  address: 'Main St',
  timezone: 'Asia/Manila',
  version: 'a'.repeat(64),
  can_edit: true
}

const identity = { actorId: 42, companyId: profile.id }

test('both menu modes and search expose the profile for accounting readers only', async () => {
  const access = createEmptyCurrentTenantAccessState(profile.id)

  const menus = () => [
    filterVerticalMenuByAccess(verticalMenu(), access),
    filterHorizontalMenuByAccess(horizontalMenu(), access)
  ]

  access.data.abilities = ['settings.write', 'journal.read']
  for (const menu of menus()) assert.doesNotMatch(JSON.stringify(menu), /Company Settings/)
  access.data.abilities = ['accounting.read']

  for (const menu of menus()) {
    assert.match(JSON.stringify(menu), /Administration.*Company Settings.*\/company\/settings/)
  }

  const response = handleNavSearchRoute(new Request('https://example.test/api/nav-search?q=company%20settings'))
  const { results } = await response.json()

  assert.equal(results[0].href, '/company/settings')
  assert.deepEqual(results[0].requiredAbilities, ['accounting.read'])

  for (const retired of ['sales.read', 'users.write', 'org_units.read', 'settings.write', 'journal.delete']) {
    access.data.fullAccess = true
    access.data.abilities = [retired]
    assert.equal(hasCurrentTenantAbility(access.data, retired), false)
  }
})

test('readers get text only; owners get five labeled fields and a read-only time zone', () => {
  function render(canEdit: boolean) {
    return renderToStaticMarkup(
      <ProfileFields profile={{ ...profile, can_edit: canEdit }} draft={{}} errors={{}} onChange={() => {}} saving={false} />
    )
  }

  const reader = render(false)
  const editor = render(true)

  assert.match(reader, /Example Cooperative/)
  assert.match(reader, /Not provided/)
  assert.doesNotMatch(reader, /<input|<textarea/)
  assert.match(editor, /Asia\/Manila/)
  assert.doesNotMatch(editor, /name="timezone"/)

  for (const key of ['name', 'display_name', 'email', 'phone', 'address']) {
    assert.match(editor, new RegExp(`name="${key}"`))
  }
})

test('partial changes allow explicit clearing, reject invalid fields and enforce all limits', () => {
  assert.deepEqual(companyChanges.parse({ name: ' New Name ', email: '  ' }), { name: 'New Name', email: null })

  for (const input of [{ name: ' ' }, { phone: 'letters' }, { email: 'no' }, { timezone: 'UTC' }, { owner_user_id: 1 }]) {
    assert.equal(companyChanges.safeParse(input).success, false)
  }

  for (const [key, limit] of Object.entries({ name: 160, display_name: 160, email: 120, phone: 40, address: 500 })) {
    const value = key === 'email' ? `${'a'.repeat(108)}@example.com` : '1'.repeat(limit)

    assert.equal(companyChanges.safeParse({ [key]: value }).success, true)
    assert.equal(companyChanges.safeParse({ [key]: `1${value}` }).success, false)
  }
})

test('GET and PATCH bind the actor and company, send only the edited fields, and never replay stale saves', async t => {
  const original = laravelBrowserClient.defaults.adapter
  const windowDescriptor = Object.getOwnPropertyDescriptor(globalThis, 'window')

  Object.defineProperty(globalThis, 'window', { configurable: true, value: new EventTarget() })
  bindAccountingSession(identity, new QueryClient())
  t.after(() => {
    laravelBrowserClient.defaults.adapter = original
    if (windowDescriptor) Object.defineProperty(globalThis, 'window', windowDescriptor)
    else Reflect.deleteProperty(globalThis, 'window')
  })

  const other = { ...identity, actorId: 43 }
  let calls = 0

  assert.notDeepEqual(profileKey(identity), profileKey(other))

  laravelBrowserClient.defaults.adapter = async config => {
    calls++
    assert.equal(config.url, '/api/v1/settings/company')
    assert.equal(config.headers.get('X-Company-ID'), identity.companyId)
    assert.equal(config.headers.get('X-Actor-ID'), String(identity.actorId))
    const response = { config, data: { data: profile }, status: 200, statusText: 'OK', headers: {} }

    if (config.method === 'get') return response
    assert.equal(config.method, 'patch')
    assert.equal(config.headers.get('X-Company-Version'), profile.version)
    assert.deepEqual(JSON.parse(config.data), { address: null })
    if (calls > 2) throw new AxiosError('Conflict', undefined, config, undefined, { ...response, status: 409 })

    return { ...response, data: { data: { ...profile, address: null, version: 'b'.repeat(64) } } }
  }

  const current = await fetchProfile(identity)
  const saved = await updateProfile(identity, current, { address: '' })

  assert.equal(saved.address, null)
  assert.notEqual(saved.version, current.version)
  await assert.rejects(updateProfile(identity, current, { address: '' }), /Conflict/)
  await assert.rejects(updateProfile(other, current, { address: '' }))
  await assert.rejects(updateProfile(identity, { ...current, can_edit: false }, { address: '' }))
  await assert.rejects(updateProfile(identity, { ...current, id: 'other' }, { address: '' }))
  assert.equal(calls, 3)
})
