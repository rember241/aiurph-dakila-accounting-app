import assert from 'node:assert/strict'
import test from 'node:test'

import { renderToStaticMarkup } from 'react-dom/server'
import { useForm } from 'react-hook-form'

import { CreateTaxSchema } from '@/features/(protected)/accounting/setup/taxes/model/taxes.schema'
import type { TaxFormValues } from '@/features/(protected)/accounting/setup/taxes/model/taxes.types'
import { JournalInputVatChoice } from '@/views/(protected)/accounting/setup/taxes/components/JournalInputVatChoice'
import { createTax, editTax, fetchTaxes } from '@/features/(protected)/accounting/setup/taxes/api/taxes.api'
import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'

const tax = { name: 'Input VAT 12%', rate: '12.00', status: 'active' }

test('only explicit input VAT accepts compatible labels and a matching optional percentage', () => {
  assert.equal(CreateTaxSchema.parse(tax).journalInputVat, false)

  for (const name of ['VAT', 'input vat', 'Recoverable Input VAT', 'Value Added Tax', 'Input Value Added Tax 12.00%']) {
    assert.equal(CreateTaxSchema.parse({ ...tax, name, journalInputVat: true }).journalInputVat, true)
  }

  for (const name of ['Output VAT', 'Withholding', 'VAT 10%', 'VAT exempt']) {
    assert.equal(CreateTaxSchema.safeParse({ ...tax, name, journalInputVat: true }).success, false)
    assert.equal(CreateTaxSchema.parse({ ...tax, name }).journalInputVat, false)
  }
})

test('the opt-in defaults off and explains editing used versus unused rates', () => {
  function Probe({ used, checked }: { used: boolean; checked?: boolean }) {
    const { control } = useForm<TaxFormValues>({ defaultValues: { journalInputVat: checked } })

    return <JournalInputVatChoice control={control} disabled={false} used={used} />
  }

  const unused = renderToStaticMarkup(<Probe used={false} />)
  const used = renderToStaticMarkup(<Probe used checked />)

  assert.doesNotMatch(unused, / checked=/)
  assert.match(unused, /in place/)
  assert.match(used, / checked=/)
  assert.match(used, /archives/)
  assert.match(used, /Unchecked rates are unavailable in journals/)
})

test('tax requests transmit explicit booleans and legacy GET rows are not opted in', async t => {
  const original = laravelBrowserClient.defaults.adapter
  const company = 'b08b2676-84c0-4ed8-924d-5467c65cd94d'
  const writes: unknown[] = []

  t.after(() => {
    laravelBrowserClient.defaults.adapter = original
  })

  laravelBrowserClient.defaults.adapter = async config => {
    if (config.method !== 'get') writes.push([config.method, JSON.parse(config.data).journalInputVat])

    return { config, headers: {}, status: 200, statusText: 'OK', data: { data: [tax, { ...tax, journalInputVat: true }] } }
  }

  await createTax(CreateTaxSchema.parse(tax), company)
  await editTax({ id: 'rate', data: CreateTaxSchema.parse({ ...tax, journalInputVat: true }) }, company)
  assert.deepEqual(writes, [['post', false], ['patch', true]])

  for (const isPaginated of [false, true]) {
    const rows = await fetchTaxes({ isPaginated }, company)

    assert.deepEqual(rows.data.map(row => row.journalInputVat), [false, true])
  }
})
