import assert from 'node:assert/strict'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AxiosError } from 'axios'
import { renderToStaticMarkup } from 'react-dom/server'

import { SettingsProvider } from '@core/contexts/settingsContext'
import { useSettings } from '@core/hooks/useSettings'
import type { Mode } from '@core/types'
import ModeDropdown from '@/components/layout/shared/ModeDropdown'
import { SystemModeScript } from '@/components/theme/SystemModeScript'
import { appearanceError, saveAppearance } from '@/features/appearance/appearance'
import { AppearanceProvider } from '@/features/appearance/AppearanceProvider'
import { AppearanceChoices } from '@/features/appearance/ProfileSettingsDialog'
import { AUTH_QUERY_KEYS } from '@/features/auth/api/auth.queries'
import { authMeUserSchema, loginResponseSchema, meResponseSchema } from '@/features/auth/model/auth.schema'
import { bindAccountingSession, browserSession } from '@/lib/axios/accounting-session'
import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'

const user = {
  id: 42,
  email: 'alex@example.test',
  name: 'Alex',
  onboarding: { required: false, has_company: true, can_create_company: false, redirect_to: '/home' },
  theme_mode: 'light' as const
}

test('only the current-user contract carries the preference; legacy accounts can omit it', () => {
  for (const mode of ['light', 'dark', 'system', null, undefined]) {
    const payload = { ...user, theme_mode: mode }

    assert.equal(authMeUserSchema.parse(payload).theme_mode, mode)
    assert.equal(meResponseSchema.parse({ user: payload }).user?.theme_mode, mode)
  }

  assert.equal(authMeUserSchema.parse({ ...user, theme_mode: 'obsolete' }).theme_mode, 'system')
  assert.deepEqual(loginResponseSchema.parse({ user }), { user: { id: 42, email: user.email, name: 'Alex' } })
})

test('the server choice wins over legacy shared mode while Sneat layout and skin survive', () => {
  function Snapshot() {
    const { settings } = useSettings()

    return <output>{[settings.mode, settings.layout, settings.skin].join(':')}</output>
  }

  function markup(mode?: Mode) {
    return renderToStaticMarkup(
      <QueryClientProvider client={new QueryClient()}>
        <SettingsProvider settingsCookie={{ mode: 'dark', layout: 'horizontal', skin: 'bordered' }} mode={mode}>
          <AppearanceProvider actorId={user.id}>
            <Snapshot />
            <ModeDropdown />
          </AppearanceProvider>
        </SettingsProvider>
      </QueryClientProvider>
    )
  }

  assert.match(markup(), /system:horizontal:bordered/)
  assert.match(markup('light'), /light:horizontal:bordered/)
  assert.match(markup('light'), /aria-label="Appearance: Light"/)
  assert.match(markup('dark'), /aria-label="Appearance: Dark"/)
})

test('System initializes the MUI attribute from the current OS without accessing browser storage', () => {
  const script = renderToStaticMarkup(<SystemModeScript />).match(/<script>([\s\S]+)<\/script>/)?.[1]

  assert.ok(script)

  for (const dark of [true, false]) {
    const attrs: string[] = []

    runInNewContext(script, {
      document: { documentElement: { setAttribute: (name: string) => attrs.push(name) } },
      window: { matchMedia: (query: string) => ({ matches: query === '(prefers-color-scheme: dark)' && dark }) }
    })
    assert.deepEqual(attrs, [dark ? 'data-dark' : 'data-light'])
  }
})

test('profile choices form one labeled native radio group with a single selected option', () => {
  const markup = renderToStaticMarkup(<AppearanceChoices value='dark' disabled={false} onChange={() => {}} />)
  const inputs = markup.match(/<input[^>]+>/g) ?? []

  assert.match(markup, /role="radiogroup"/)
  assert.match(markup, /aria-labelledby="appearance-label"/)
  assert.match(markup, /aria-describedby="appearance-help"/)
  assert.equal(inputs.length, 3)
  assert.ok(inputs.every(input => input.includes('type="radio"') && input.includes('name="appearance"')))
  assert.equal(inputs.filter(input => input.includes('checked=""')).length, 1)
  assert.match(inputs.find(input => input.includes('checked=""')) ?? '', /value="dark"/)
})

test('PATCH asserts only the server actor, preserves the auth snapshot age and rejects a late actor switch', async t => {
  const original = laravelBrowserClient.defaults.adapter
  const client = new QueryClient()
  let calls = 0

  t.after(() => { laravelBrowserClient.defaults.adapter = original })
  client.setQueryData(AUTH_QUERY_KEYS.me, { user }, { updatedAt: 123 })

  laravelBrowserClient.defaults.adapter = async config => {
    calls++
    assert.equal(config.url, '/api/v1/me/appearance')
    assert.equal(config.method, 'patch')
    assert.equal(config.headers.get('X-Actor-ID'), '42')
    assert.equal(config.headers.has('X-Company-ID'), false)
    assert.deepEqual(JSON.parse(config.data), { theme_mode: 'dark' })
    if (calls === 2) client.setQueryData(AUTH_QUERY_KEYS.me, { user: { ...user, id: 43 } })

    return { config, data: { data: { theme_mode: 'dark' } }, status: 200, statusText: 'OK', headers: {} }
  }

  await assert.rejects(saveAppearance(client, 43, 'dark'))
  await saveAppearance(client, 42, 'dark')
  assert.deepEqual(client.getQueryData(AUTH_QUERY_KEYS.me), { user: { ...user, theme_mode: 'dark' } })
  assert.equal(client.getQueryState(AUTH_QUERY_KEYS.me)?.dataUpdatedAt, 123)
  await assert.rejects(saveAppearance(client, 42, 'dark'), error => /Reload/.test(appearanceError(error)))
  assert.deepEqual(client.getQueryData(AUTH_QUERY_KEYS.me), { user: { ...user, id: 43 } })
  assert.equal(calls, 2)
})

test('unconfirmed saves leave the old mode in place and session conflicts block stale submissions', async t => {
  const original = laravelBrowserClient.defaults.adapter
  const descriptor = Object.getOwnPropertyDescriptor(globalThis, 'window')
  const client = new QueryClient()
  let calls = 0

  Object.defineProperty(globalThis, 'window', { configurable: true, value: new EventTarget() })
  t.after(() => {
    laravelBrowserClient.defaults.adapter = original
    if (descriptor) Object.defineProperty(globalThis, 'window', descriptor)
    else Reflect.deleteProperty(globalThis, 'window')
  })
  bindAccountingSession({ actorId: 42, companyId: 'example' }, client)
  client.setQueryData(AUTH_QUERY_KEYS.me, { user })

  laravelBrowserClient.defaults.adapter = async config => {
    const response = { config, data: { data: { theme_mode: 'light' } }, status: 200, statusText: 'OK', headers: {} }

    calls++
    if (calls === 1) return response
    if (calls === 2) throw new AxiosError('Unavailable', undefined, config, undefined, { ...response, status: 503 })
    throw new AxiosError('Conflict', undefined, config, undefined, {
      ...response, status: 409, headers: { 'x-session-changed': '1' }
    })
  }

  await assert.rejects(saveAppearance(client, 42, 'system'), error => /previous theme/.test(appearanceError(error)))
  await assert.rejects(saveAppearance(client, 42, 'dark'), error => /try again/.test(appearanceError(error)))
  await assert.rejects(saveAppearance(client, 42, 'dark'), error => /Reload/.test(appearanceError(error)))
  assert.equal(browserSession()?.blocked, true)
  await assert.rejects(saveAppearance(client, 42, 'dark'))
  assert.deepEqual(client.getQueryData(AUTH_QUERY_KEYS.me), { user })
  assert.equal(calls, 3)
})
