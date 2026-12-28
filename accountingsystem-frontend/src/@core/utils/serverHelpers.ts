// Next Imports
import { cookies } from 'next/headers'

// Third-party Imports
import 'server-only'

// Type Imports
import type { Settings } from '@core/contexts/settingsContext'
import type { SystemMode } from '@core/types'

// Config Imports
import themeConfig from '@configs/themeConfig'
import { getServerAuthenticatedUser } from '@/lib/server-session'

export const getSettingsFromCookie = async (): Promise<Settings> => {
  const cookieStore = await cookies()

  const cookieName = themeConfig.settingsCookieName

  try {
    return JSON.parse(cookieStore.get(cookieName)?.value || '{}') ?? {}
  } catch {
    return {}
  }
}

export const getMode = async () => {
  // The session is request-cached. A browser cookie can belong to a previous user.
  const user = await getServerAuthenticatedUser()

  return user?.theme_mode ?? themeConfig.mode
}

export const getSystemMode = async (): Promise<SystemMode> => {
  const cookieStore = await cookies()
  const mode = await getMode()

  const colorPrefCookie = cookieStore.get('colorPref')?.value === 'dark' ? 'dark' : 'light'

  return mode === 'system' ? colorPrefCookie : mode
}

export const getServerMode = async () => {
  const mode = await getMode()
  const systemMode = await getSystemMode()

  return mode === 'system' ? systemMode : mode
}

export const getSkin = async () => {
  const settingsCookie = await getSettingsFromCookie()

  return settingsCookie.skin || 'default'
}
