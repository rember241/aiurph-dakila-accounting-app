import { useEffect } from 'react'

import { useQueryClient } from '@tanstack/react-query'

// Recheck the session against the company this tab is displaying. The page
// boundary requires a reload if the returned tenant differs from the profile.
export function useRecheckReportAccess(rejected: boolean) {
  const client = useQueryClient()

  useEffect(() => {
    if (rejected) void client.invalidateQueries({ queryKey: ['auth', 'tenant-access'] })
  }, [client, rejected])
}
