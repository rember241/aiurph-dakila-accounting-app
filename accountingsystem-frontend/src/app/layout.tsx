import type { Metadata } from 'next'

// Third-party Imports
import 'react-perfect-scrollbar/dist/css/styles.css'

// Type Imports
import type { ChildrenType } from '@core/types'

// Util Imports
import { getMode } from '@core/utils/serverHelpers'
import { SystemModeScript } from '@/components/theme/SystemModeScript'

// Style Imports
import '@/app/globals.css'

// Generated Icon CSS Imports
import '@assets/iconify-icons/generated-icons.css'
import QueryProvider from '@/providers/QueryProvider'

export const metadata: Metadata = {
  title: {
    default: 'Dakila Accounting',
    template: '%s | Dakila Accounting'
  },
  description: 'Clear, dependable accounting for growing businesses.'
}

const RootLayout = async (props: ChildrenType) => {
  const { children } = props

  const mode = await getMode()
  const direction = 'ltr'

  return (
    <html
      id='__next'
      lang='en'
      dir={direction}
      data-light={mode === 'light' ? '' : undefined}
      data-dark={mode === 'dark' ? '' : undefined}
      suppressHydrationWarning
    >
      <body className='flex is-full min-bs-full flex-auto flex-col'>
        {mode === 'system' && <SystemModeScript />}
        <QueryProvider>{children}</QueryProvider>
      </body>
    </html>
  )
}

export default RootLayout
