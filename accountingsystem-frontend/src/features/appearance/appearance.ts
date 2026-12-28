import type { QueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { z } from 'zod'

import type { Mode } from '@core/types'
import { AUTH_QUERY_KEYS } from '@/features/auth/api/auth.queries'
import { themeModeSchema, type MeResponse } from '@/features/auth/model/auth.schema'
import { blockAccountingSession, browserSession } from '@/lib/axios/accounting-session'
import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'

export const appearanceOptions = [
  { mode: 'light', label: 'Light', icon: 'bx-sun' },
  { mode: 'dark', label: 'Dark', icon: 'bx-moon' },
  { mode: 'system', label: 'System', icon: 'bx-desktop' }
] as const

const responseSchema = z.object({ data: z.object({ theme_mode: themeModeSchema }) })

class ChangedSession extends Error {}

function assertActor(client: QueryClient, actorId: number) {
  const session = browserSession()
  const cached = client.getQueryData<MeResponse>(AUTH_QUERY_KEYS.me)

  if (
    !Number.isSafeInteger(actorId) ||
    actorId < 1 ||
    (cached && cached.user?.id !== actorId) ||
    (session && (session.blocked || session.actorId !== actorId || session.client !== client))
  ) {
    throw new ChangedSession()
  }
}

export async function saveAppearance(client: QueryClient, actorId: number, mode: Mode) {
  assertActor(client, actorId)

  try {
    const response = await laravelBrowserClient.patch(
      '/api/v1/me/appearance',
      { theme_mode: themeModeSchema.parse(mode) },
      { headers: { 'X-Actor-ID': String(actorId) } }
    )

    assertActor(client, actorId)
    if (responseSchema.parse(response.data).data.theme_mode !== mode) throw new Error('Unconfirmed appearance')
  } catch (error) {
    if (isAxiosError(error) && error.response?.status === 409) {
      if (error.response.headers['x-session-changed'] === '1') blockAccountingSession()
      throw new ChangedSession()
    }

    throw error
  }

  // Don't mark an errored or stale authorization snapshot as freshly verified.
  const state = client.getQueryState<MeResponse>(AUTH_QUERY_KEYS.me)

  if (
    state?.status === 'success' &&
    !state.isInvalidated &&
    state.fetchStatus === 'idle' &&
    state.data?.user?.id === actorId
  ) {
    client.setQueryData<MeResponse>(
      AUTH_QUERY_KEYS.me,
      { ...state.data, user: { ...state.data.user, theme_mode: mode } },
      { updatedAt: state.dataUpdatedAt }
    )
  }
}

export function appearanceError(error: unknown) {
  if (error instanceof ChangedSession || (isAxiosError(error) && error.response?.status === 401)) {
    return 'Your session changed. Reload to check your account before saving.'
  }

  return 'Could not confirm your appearance change. Your previous theme is still in use. Please try again.'
}
