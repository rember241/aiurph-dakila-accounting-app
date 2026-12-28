// Run before the shell paints. MUI's stock init script consults localStorage
// before its default, even when the provider's storage manager is disabled.
const detectScheme = `document.documentElement.setAttribute(
  window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'data-dark' : 'data-light', ''
)`

export function SystemModeScript() {
  return <script dangerouslySetInnerHTML={{ __html: detectScheme }} />
}
