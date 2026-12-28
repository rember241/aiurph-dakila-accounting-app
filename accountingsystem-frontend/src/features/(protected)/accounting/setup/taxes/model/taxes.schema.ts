import { z } from 'zod'

export function compatibleInputVat(name: string, rate: number) {
  const match = /^(?:vat|input vat|recoverable input vat|value added tax|input value added tax)(?: +(\d{1,3}(?:\.\d{1,2})?) *%)?$/i.exec(
    name.trim()
  )

  return !!match && (match[1] === undefined || Number(match[1]) === rate)
}

// Enum
const TAX_STATUS = ['active', 'inactive']

// Schema for creating a new tax
export const CreateTaxSchema = z.object({
  name: z.string().trim().min(1, { error: 'Required' }).max(255),
  rate: z.coerce
    .number()
    .min(0.01, { error: 'Rate must be a minimum of 0.01' })
    .max(100.0, { error: 'Rate must not exceed 100' })
    .multipleOf(0.01, { error: 'Use at most two decimal places.' }),
  journalInputVat: z.boolean().default(false),
  status: z.enum(TAX_STATUS)
}).refine(tax => !tax.journalInputVat || compatibleInputVat(tax.name, tax.rate), {
  path: ['name'],
  message: 'Use VAT, Input VAT, Recoverable Input VAT, Value Added Tax or Input Value Added Tax, optionally followed by the matching rate (e.g. Input VAT 12%).'
})
