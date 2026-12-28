// React Imports
import { useEffect } from 'react'

// MUI Imports
import { useColorScheme } from '@mui/material/styles'

// Hook Imports
import { useSettings } from '@core/hooks/useSettings'

const ModeChanger = () => {
  // Hooks
  const { setMode } = useColorScheme()
  const { settings } = useSettings()

  useEffect(() => {
    // MUI follows matchMedia while in System mode, including changes after mount.
    if (settings.mode) setMode(settings.mode)
  }, [settings.mode, setMode])

  return null
}

export default ModeChanger
