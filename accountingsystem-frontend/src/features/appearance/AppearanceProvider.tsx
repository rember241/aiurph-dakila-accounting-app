'use client'

import { createContext, useContext, useRef, useState, type ReactNode } from 'react'

import Alert from '@mui/material/Alert'
import Snackbar from '@mui/material/Snackbar'
import { useQueryClient } from '@tanstack/react-query'

import { useSettings } from '@core/hooks/useSettings'
import type { Mode } from '@core/types'
import { appearanceError, saveAppearance } from './appearance'

type Appearance = {
  actorId: number
  mode: Mode
  saving: boolean
  save: (next: Mode) => Promise<string | null>
}

const AppearanceContext = createContext<Appearance | null>(null)

export function useAppearance() {
  const value = useContext(AppearanceContext)

  if (!value) throw new Error('Appearance controls require a signed-in user.')

  return value
}

export function AppearanceProvider({ actorId, children }: { actorId: number; children: ReactNode }) {
  const client = useQueryClient()
  const { settings, updateSettings } = useSettings()
  const mode = settings.mode ?? 'system'
  const pending = useRef(false)
  const [saving, setSaving] = useState(false)
  const [saved, setSaved] = useState(false)

  // Both entry points share a single in-flight save. Never apply an unconfirmed
  // choice to the workspace, or remount a page containing an unsaved journal.
  async function save(next: Mode) {
    if (pending.current) return 'An appearance change is already being saved.'
    if (next === mode) return null
    pending.current = true
    setSaved(false)
    setSaving(true)

    try {
      await saveAppearance(client, actorId, next)
      updateSettings({ mode: next }, { updateCookie: false })
      setSaved(true)

      return null
    } catch (error) {
      return appearanceError(error)
    } finally {
      pending.current = false
      setSaving(false)
    }
  }

  return (
    <AppearanceContext.Provider value={{ actorId, mode, saving, save }}>
      {children}
      <Snackbar open={saved} autoHideDuration={4000} onClose={() => setSaved(false)}>
        <Alert role='status' severity='success' onClose={() => setSaved(false)}>Appearance saved.</Alert>
      </Snackbar>
    </AppearanceContext.Provider>
  )
}
