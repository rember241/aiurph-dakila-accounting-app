import assert from 'node:assert/strict'
import test from 'node:test'

import { isCancelledError, QueryClient, QueryObserver } from '@tanstack/react-query'

import { canExport, isPartialStatement, reportRequest } from './report-request'

function request(company: string, generation: number, date: string, load: () => Promise<number[]>) {
  return reportRequest('trialBalance', company, 'view', { generation, filters: { date } }, load)
}

test('a delayed response cannot replace a newer submission, including a retry for the same date', async () => {
  const client = new QueryClient()
  const first = Promise.withResolvers<number[]>()
  const started = Promise.withResolvers<AbortSignal>()

  const old = reportRequest(
    'trialBalance',
    'a',
    'view',
    { generation: 0, filters: { date: '2026-12-01' } },
    (_, context) => {
      assert.equal(context.companyId, 'a')
      started.resolve(context.signal)

      return first.promise
    }
  )

  const latest = request('a', 1, '2026-12-01', async () => [2])
  const observer = new QueryObserver(client, old)
  const unsubscribe = observer.subscribe(() => {})
  const pending = client.fetchQuery(old)
  const signal = await started.promise
  const cancelled = assert.rejects(pending, isCancelledError)

  observer.setOptions(latest)
  assert.equal(signal.aborted, true)
  assert.equal(observer.getCurrentResult().data, undefined)
  await cancelled
  await client.fetchQuery(latest)
  first.resolve([1])
  assert.equal(client.getQueryData(old.queryKey), undefined)
  assert.deepEqual(observer.getCurrentResult().data, { data: [2], filters: { date: '2026-12-01' } })
  unsubscribe()
  client.clear()
})

test('switching companies withdraws successful data before the next response', async () => {
  const client = new QueryClient()
  const first = request('a', 0, '2026-12-01', async () => [1])
  const next = Promise.withResolvers<number[]>()
  const second = request('b', 0, '2026-12-01', () => next.promise)
  const observer = new QueryObserver(client, first)
  const unsubscribe = observer.subscribe(() => {})

  await client.fetchQuery(first)
  assert.equal(canExport(observer.getCurrentResult()), true)
  observer.setOptions(second)
  assert.equal(observer.getCurrentResult().data, undefined)
  assert.equal(canExport(observer.getCurrentResult()), false)
  next.resolve([2])
  await client.fetchQuery(second)
  assert.deepEqual(observer.getCurrentResult().data?.data, [2])
  unsubscribe()
  client.clear()
})

test('failed refresh keeps successful data with its filters but blocks export until recovery', async () => {
  const client = new QueryClient()
  let fail = false

  const options = request('a', 0, '2026-12-01', async () => {
    if (fail) throw new Error('Unavailable')

    return [42]
  })

  const observer = new QueryObserver(client, options)
  const unsubscribe = observer.subscribe(() => {})
  const success = await client.fetchQuery(options)

  assert.equal(canExport(observer.getCurrentResult()), true)
  fail = true
  const refresh = client.invalidateQueries({ queryKey: ['trialBalance', 'a'] })

  assert.equal(canExport(observer.getCurrentResult()), false)
  await refresh
  assert.equal(observer.getCurrentResult().data, success)
  assert.equal(observer.getCurrentResult().isError, true)
  assert.equal(canExport(observer.getCurrentResult()), false)
  fail = false
  await observer.refetch()
  assert.equal(canExport(observer.getCurrentResult()), true)
  assert.notEqual(observer.getCurrentResult().data, success)
  unsubscribe()
  client.clear()
})

test('failed new filters and another company cannot reuse cached success', async () => {
  const client = new QueryClient()
  const good = request('a', 0, '2026-12-01', async () => [1])
  const other = request('b', 0, '2026-12-01', async () => [2])

  const bad = request('a', 1, '2026-12-02', async () => {
    throw new Error('Invalid date')
  })

  await client.fetchQuery(good)
  await assert.rejects(client.fetchQuery(bad), /Invalid date/)
  assert.equal(canExport(client.getQueryState(bad.queryKey)), false)
  assert.equal(client.getQueryData(other.queryKey), undefined)
  assert.deepEqual(client.getQueryData(good.queryKey), { data: [1], filters: { date: '2026-12-01' } })
  client.clear()
})

test('partial statements compare account membership, not just counts', () => {
  const accounts = [{ id: '1' }, { id: '2' }]

  assert.equal(isPartialStatement(['2', '1'], accounts), false)
  assert.equal(isPartialStatement(['1'], accounts), true)
  assert.equal(isPartialStatement(['1', '3'], accounts), true)
  assert.equal(isPartialStatement(['1', '2'], [{ id: '1' }, { id: '1' }]), true)
})
