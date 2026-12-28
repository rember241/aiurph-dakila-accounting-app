import Box from '@mui/material/Box'

import PrintableReportFrame from '@components/app/Accounting/PrintableReportFrame'
import { money, type Overview } from '@/features/(protected)/accounting/reports/fund-overview/api'

type Props = {
  companyName: string
  dates: string
  data: Overview
  currencyReview?: string
}

// Print the full applied result, independent of the screen search, collapsed
// exceptions and the number of columns that fit on the current device.
export default function FundOverviewPrint({ companyName, dates, data, currencyReview }: Props) {
  const rows = data.unassigned ? [...data.funds, data.unassigned] : data.funds
  const fields = ['opening', 'operating', 'other', 'change', 'closing', 'difference'] as const

  const labels = {
    opening: 'Opening', operating: 'Operating result', other: 'Other changes',
    change: 'Change', closing: 'Closing', difference: 'Difference'
  }

  // Split wide amounts across tables, repeating the fund name for each set.
  const longest = [data.totals, ...rows].reduce(
    (max, row) => Math.max(max, ...fields.map(key => money(row[key]).length)), 0
  )

  const width = longest > 22 ? 2 : longest > 12 ? 3 : 6
  const groups = Array.from({ length: fields.length / width }, (_, i) => fields.slice(i * width, (i + 1) * width))

  return (
    <Box sx={{ display: 'none', displayPrint: 'block' }}>
      <PrintableReportFrame
        company={null}
        fallbackCompanyName={companyName}
        documentTitle='Fund Overview'
        subtitle={`${dates} · ${data.currency}`}
      >
        <Box
          sx={{
            fontSize: 11,
            lineHeight: 1.45,
            overflowWrap: 'anywhere',
            '& th, & td': { p: 1, textAlign: 'right', verticalAlign: 'top', borderBottom: '1px solid #cbd5e1' },
            '& th:first-child': { textAlign: 'left', width: '22%' },
            '& td': { whiteSpace: 'nowrap', fontVariantNumeric: 'tabular-nums' },
            '& tr': { breakInside: 'avoid' },
            '& p, & table': { mb: 2 }
          }}
        >
          {data.incomplete && <p>Incomplete positions. Figures include only classified accounts.</p>}
          {currencyReview && <p>{currencyReview}</p>}
          <p>
            Position is assets less liabilities. Other changes include direct equity entries. Transfers cannot be
            verified.
          </p>
          {groups.map(group => (
          <table key={group[0]} style={{ tableLayout: 'fixed', width: '100%' }}>
            <thead>
              <tr>
                <th scope='col'>Fund</th>
                {group.map(key => <th key={key} scope='col'>{labels[key]}</th>)}
              </tr>
            </thead>
            <tbody>
              {rows.map(row => (
                <tr key={row.id}>
                  <th scope='row'>
                    {row.name}
                    {row.status !== 'active' && row.id !== 'unassigned' && ` (${row.status})`}
                  </th>
                  {group.map(key => (
                    <td key={key}>{money(row[key])}</td>
                  ))}
                </tr>
              ))}
              <tr>
                <th scope='row'>Company total</th>
                {group.map(key => (
                  <td key={key}>
                    <strong>{money(data.totals[key])}</strong>
                  </td>
                ))}
              </tr>
            </tbody>
          </table>
          ))}
          <p>Difference is closing position less equity and unclosed earnings.</p>
          {data.issues.map(issue => (
            <p key={issue}>{issue}</p>
          ))}
          {rows.map(
            row =>
              row.issues.length > 0 && (
                <p key={row.id}>
                  <strong>{row.name}: </strong>
                  {row.issues.join(' ')}
                </p>
              )
          )}
        </Box>
      </PrintableReportFrame>
    </Box>
  )
}
