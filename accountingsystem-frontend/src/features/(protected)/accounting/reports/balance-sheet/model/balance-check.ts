import { formatReportMoney, ReportDecimal } from '../../report-money'
import type { GenerateBalanceSheetResponse } from './balance-sheet.types'

type Totals = Pick<GenerateBalanceSheetResponse, 'labels' | 'totalAssets' | 'totalLiabilitiesEquities'>

// Laravel includes comparison dates and, for a single comparison, a variance column.
export function balanceCheck({ labels, totalAssets, totalLiabilitiesEquities }: Totals) {
  if (!labels.length || labels.length !== totalAssets.length || labels.length !== totalLiabilitiesEquities.length) {
    return { label: 'Review required', message: 'Some columns are missing totals. Generate the report again.' }
  }

  const differences = labels.flatMap((label, index) => {
    const difference = new ReportDecimal(totalAssets[index]).minus(totalLiabilitiesEquities[index])

    return difference.isZero() ? [] : [`${label}: ${formatReportMoney(difference)}`]
  })

  return differences.length
    ? { label: 'Out of balance', message: `Assets minus liabilities and equity: ${differences.join('; ')}.` }
    : { label: 'Totals balance', message: '' }
}
