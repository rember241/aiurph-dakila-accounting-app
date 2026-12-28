import assert from 'node:assert/strict'
import test from 'node:test'

import { PathnameContext } from 'next/dist/shared/lib/hooks-client-context.shared-runtime'

import { renderToStaticMarkup } from 'react-dom/server'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { GridRenderCellParams } from '@mui/x-data-grid'

import CurrentTenantAccessProvider from '@/features/auth/access/components/CurrentTenantAccessProvider'
import { createEmptyCurrentTenantAccessState } from '@/features/auth/access/model/access.schema'
import type { TaxColumn } from '@/features/(protected)/accounting/setup/taxes/model/taxes.types'
import getTaxColumns from '@/views/(protected)/accounting/setup/taxes/components/TaxColumns'

test('the header and empty-state creation controls require current-company accounting.create', async t => {
  // Node cannot load the DataGrid stylesheet.
  require.extensions['.css'] = () => {}
  t.after(() => {
    delete require.extensions['.css']
  })
  const { default: TaxesPage } = await import('@/views/(protected)/accounting/setup/taxes/TaxesPage')
  const company = crypto.randomUUID()

  const render = (abilities: string[], tenantId: string | null = company, disabledModules: string[] = []) => {
    const client = new QueryClient()
    const access = createEmptyCurrentTenantAccessState(tenantId)

    access.data.abilities = abilities
    access.data.disabledModules = disabledModules
    client.setQueryData(['auth', 'me'], { user: { id: 1, company: { id: company } } })
    client.setQueryData(
      ['taxes', company, { isPaginated: true, search: '', status: '', perPage: 10, sort: 'name', currentPage: 1, order: 'asc' }],
      { data: [], meta: { total: 0 } }
    )
    t.after(() => client.clear())

    return renderToStaticMarkup(
      <PathnameContext.Provider value='/accounting/setup/taxes'>
        <QueryClientProvider client={client}>
          <CurrentTenantAccessProvider initialState={access}>
            <TaxesPage />
          </CurrentTenantAccessProvider>
        </QueryClientProvider>
      </PathnameContext.Provider>
    )
  }

  const create = ['accounting.read', 'accounting.create']

  for (const markup of [
    render(['accounting.read', 'journal.read']),
    render(['journal.read', 'journal.create', 'accounting.write', 'accounting.delete']),
    render(create, null),
    render(create, crypto.randomUUID()),
    render(create, company, ['accounting'])
  ]) {
    assert.match(markup, /Search taxes/)
    assert.doesNotMatch(markup, /New Tax|Create Tax/)
  }

  const allowed = render(create)

  assert.match(allowed, /New Tax<\/button>/)
  assert.match(allowed, /Create Tax<\/button>/)
})

test('the grid omits unused actions and independently exposes labelled edit and delete controls', () => {
  const params = { row: { name: 'VAT' } } as GridRenderCellParams<TaxColumn>

  for (const edit of [false, true]) {
    for (const remove of [false, true]) {
      const columns = getTaxColumns({
        onEdit: edit ? () => {} : undefined,
        onDelete: remove ? () => {} : undefined
      })

      const actions = columns.find(column => column.field === 'actions')
      const markup = renderToStaticMarkup(<>{actions?.renderCell?.(params)}</>)

      assert.equal(!!actions, edit || remove)
      assert.equal(markup.includes('aria-label="Edit VAT"'), edit)
      assert.equal(markup.includes('aria-label="Delete VAT"'), remove)
    }
  }
})
