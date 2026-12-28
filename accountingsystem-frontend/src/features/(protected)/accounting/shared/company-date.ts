/** Financial dates are civil days in the active company, independent of the browser's zone. */
export function companyCutoff(timeZone: string, now = new Date()) {
  if (!timeZone) return null

  try {
    return new Intl.DateTimeFormat('sv-SE', { timeZone }).format(now)
  } catch {
    return null
  }
}
