---
name: Dakila Free Accounting
colors:
  primary: "#1F7A63"
  on-primary: "#FFFFFF"
  secondary: "#081C2D"
  background: "#F5F7FA"
  on-background: "#081C2D"
  surface: "#FFFFFF"
  on-surface: "#081C2D"
  dark-background: "#081C2D"
  dark-surface: "#102A3A"
  success: "#71DD37"
  warning: "#FFAB00"
  error: "#FF3E1D"
  info: "#03C3EC"
spacing:
  unit: 4px
rounded:
  DEFAULT: 6px
---
# Design system: Dakila Free Accounting

## 1. Visual theme

The existing Sneat/MUI workspace keeps account names and figures close together for comparison. A fixed header and vertical navigation frame the current company’s work. The register is the primary surface. Filters and actions stay close to the records they affect.

Follow `accountingsystem-frontend/src/configs/themeConfig.ts`, `src/@core/theme/` and the MUI variables mapped in `src/app/globals.css`. Use system light/dark mode and retain the horizontal and collapsed navigation options.

## 2. Color roles

Light mode uses white paper on cool gray with navy text. Dark mode uses blue slate on navy with light gray text. Emerald is the default action color; navy is the alternate. The accounting boundary mixes primary and text colors for legible action labels and focus rings. Use lime for active status, amber for review, red for destructive actions and cyan for information. Keep text labels on every status and use the theme's contrasting foreground on tinted surfaces.

## 3. Typography

Use the existing local Satoshi sans serif and system fallbacks. Headings H1–H6 use weight 500 at 46, 38, 28, 24, 18 and 15 px. Body and buttons use 15/22 px with sentence case. Secondary text uses 13/20 px; captions use 13/18 px and 0.4 px tracking. Give money tabular figures, grouping and two decimals. Keep signs visible. Distinguish unavailable figures, zero and unverified currency.

## 4. Components and states

**Profile settings** opens from the account menu. Keep identity read-only and group Light, Dark and System as labeled radios. The toolbar shortcut reflects the saved choice. Keep the workspace theme stable on a failed save and focus the error for retry.

**Ledger currency** belongs in Accounting Setup. Show PHP (₱) for confirmed books, one clear qualification for unconfirmed reports and a distinct unavailable state if the lookup fails. Owners can follow a review link from read-only screens. Keep journal editors free of links that discard drafts. Keep denomination outside numeric cells; preserve the same company, dates, currency and full applied scope on white paper.

**Company Settings** lives under Administration. Show the current company name, display name, email, phone, address and read-only time zone. Use visible labels and the existing MUI field styles. Keep the form in one column on phones. Show Save changes and Cancel only for owners. Explain read-only access, preserve input on recoverable errors, and require a reload when another edit has superseded the form. Announce validation and save results to keyboard and screen-reader users.

- Use contained buttons for the primary command, outlines for secondary actions and compact Boxicons with descriptive names and focusable tooltips in registers. Keep hover, focus, busy and disabled states distinct. Reuse MUI's transitions.
- Use theme paper, restrained shadows and 6 px corners for registers and forms. A named drawer contains editing or activity. A dialog confirms a destructive action or shows a fund breakdown. State what remains in progress when dismissal is possible.
- Keep labels visible on inputs. Show validation beside the affected field or in a form alert. Show saved values as wrapping text for read-only users.
- Keep date presets, the applied reporting period and scope warnings near the figures. Disable stale exports. Use the same submitted period for the report and its drill-downs.

## 5. Layout and accessibility

Spacing uses 4 px steps with 24 px shell padding and a 2,000 px compact maximum. Use `CustomTable` for server-paged registers with numbered pages and a row-count picker. Center cells vertically, left-align descriptions and right-align figures. Retain the grid's keyboard navigation.

Below 1,280 px the journal register switches to compact rows. Fund positions move the breakdown into expandable checks below 1,024 px and move checks under the name below 600 px. Allow named, keyboard-focusable horizontal scrolling for wide figures. Fund details use a full-screen dialog on narrow or coarse-pointer devices. Aim for 44 px touch targets. Keep visible focus and restore it on dismissal.

Print the complete applied report on white with repeated column headers, account or fund names, exact totals and review notes. Split long sets of figures across tables. Hide workspace controls and open dialogs.

## 6. Design references

For an accounting register, start with an emerald primary command, a labeled search field, status filters and compact actions on a white or blue-slate surface. For a fund report, start with the company, period and units, then show opening, change and closing with a breakdown by fund. Check long names and large amounts first. Use synthetic data. Template, font and artwork redistribution requires separate clearance.
