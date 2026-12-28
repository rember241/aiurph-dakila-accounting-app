/** The session selects the company. This header rejects a stale tab after a company switch. */
export function companyRequest(companyId: string | null | undefined, signal?: AbortSignal) {
  if (!companyId?.trim()) throw new Error('Select a company first.')

  return { headers: { 'X-Company-ID': companyId }, signal }
}
