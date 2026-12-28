import assert from 'node:assert/strict'
import test from 'node:test'

import { AxiosError } from 'axios'
import { renderToStaticMarkup } from 'react-dom/server'

import { CompanyOnboardingApiError, completeCompanyOnboarding } from '@/features/onboarding/api/company-onboarding.api'
import { companyOnboardingSteps } from '@/features/onboarding/model/company-onboarding.milestones'
import { laravelBrowserClient } from '@/lib/axios/auth/laravel-browser-client'
import LedgerCurrencyChoice, {
  createCompanyLabel,
  initialCurrencyChoice
} from '@/views/onboarding/company/components/LedgerCurrencyChoice'

test('final review visibly selects PHP and names the confirmation, with an explicit opt-out', () => {
  function render(value: 'PHP' | null) {
    return renderToStaticMarkup(<LedgerCurrencyChoice disabled={false} value={value} onChange={() => {}} />)
  }

  assert.ok(companyOnboardingSteps.at(-1)?.fields?.includes('ledgerCurrency'))
  const initial = render(initialCurrencyChoice)

  assert.match(initial, /Philippine peso \(PHP\)/)
  assert.match(initial, /Leave unconfirmed/)
  assert.match(initial, /<input[^>]*checked=""[^>]*value="PHP"/)
  assert.match(createCompanyLabel(initialCurrencyChoice), /Confirm PHP and create company/)
  assert.match(render(null), /<input[^>]*checked=""[^>]*value="unconfirmed"/)
  assert.match(createCompanyLabel(null), /without confirming currency/)
})

test('both chart modes send only the explicit top-level choice; missing input never becomes PHP', async t => {
  const original = laravelBrowserClient.defaults.adapter

  t.after(() => { laravelBrowserClient.defaults.adapter = original })

  const input = {
    companyName: 'Example Cooperative',
    companySlug: 'example',
    companyTimezone: 'Asia/Manila',
    createRootOrgUnit: false,
    rootOrgUnitName: '',
    fiscalYearCode: 'FY2026',
    fiscalYearName: 'Fiscal Year 2026',
    fiscalYearStartDate: '2026-01-01',
    fiscalYearEndDate: '2026-12-31'
  }

  const calls: { ledger_currency?: 'PHP' | null; accounts_setup: { mode: string } }[] = []
  let reject = false
  let retry = false

  laravelBrowserClient.defaults.adapter = async config => {
    if (config.url === '/sanctum/csrf-cookie') {
      return { config, data: null, status: 204, statusText: 'OK', headers: {} }
    }

    assert.equal(config.url, '/api/v1/me/onboarding/company-setup')
    assert.equal(config.method, 'post')
    assert.equal(config.headers.get('X-Actor-ID'), '37')
    const body = JSON.parse(config.data)

    calls.push(body)

    if (retry) {
      retry = false
      throw new AxiosError('Expired', undefined, config, undefined, {
        config, status: 419, statusText: 'Expired', headers: {}, data: {}
      })
    }

    if (reject) {
      throw new AxiosError('Invalid', undefined, config, undefined, {
        config, status: 422, statusText: 'Invalid', headers: {},
        data: { errors: { ledger_currency: ['Review this selection.'] } }
      })
    }

    const id = '8d5e8894-740c-42a0-8f1a-194a3c46388e'

    const data = {
      tenant: { ...body.company, id },
      organization: { root_org_unit: null },
      fiscal_year: {
        ...body.fiscal_year, id, status: 'open', is_current: true, closed_at: null, created_at: '', updated_at: ''
      },
      accounts_setup: { ...body.accounts_setup, created_count: body.accounts_setup.mode === 'empty' ? 0 : 101 }
    }

    return { config, data: { data, message: 'Created' }, status: 201, statusText: 'Created', headers: {} }
  }

  for (const accountsSetupMode of ['generated', 'empty']) {
    for (const ledgerCurrency of ['PHP', null, undefined]) {
      const selection = ledgerCurrency === undefined ? {} : { ledgerCurrency }

      await completeCompanyOnboarding({ ...input, accountsSetupMode, ...selection }, 37)
      const body = calls.at(-1)!

      assert.equal(body.accounts_setup.mode, accountsSetupMode)
      assert.equal(Object.hasOwn(body, 'ledger_currency'), ledgerCurrency !== undefined)
      assert.equal(body.ledger_currency, ledgerCurrency)
    }
  }

  await assert.rejects(completeCompanyOnboarding({ ...input, accountsSetupMode: 'empty', ledgerCurrency: 'USD' }, 37))
  assert.equal(calls.length, 6)
  retry = true
  await completeCompanyOnboarding({ ...input, accountsSetupMode: 'empty', ledgerCurrency: 'PHP' }, 37)
  assert.equal(calls.length, 8)
  assert.deepEqual(calls[6], calls[7])
  reject = true
  await assert.rejects(
    completeCompanyOnboarding({ ...input, accountsSetupMode: 'generated', ledgerCurrency: 'PHP' }, 37),
    error => error instanceof CompanyOnboardingApiError && error.fieldErrors?.ledger_currency?.[0] === 'Review this selection.'
  )
})
