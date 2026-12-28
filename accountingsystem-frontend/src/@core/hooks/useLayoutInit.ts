'use client'

// React Imports
import { useEffect } from 'react'

// Hook Imports
import { useCookie, useMedia } from 'react-use'

const useLayoutInit = (colorSchemeFallback: 'light' | 'dark') => {
  const [, updateCookieColorPref] = useCookie('colorPref')
  const isDark = useMedia('(prefers-color-scheme: dark)', colorSchemeFallback === 'dark')

  useEffect(() => {
    // Only a device hint for server-rendered shadows, never the account choice.
    updateCookieColorPref(isDark ? 'dark' : 'light')
  }, [isDark, updateCookieColorPref])
}

export default useLayoutInit
