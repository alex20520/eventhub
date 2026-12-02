import { getEvent } from '@repo/api'
import { createClient } from '@repo/api/client'
import { fakeEventResponse } from '@repo/api/mocks'
import { getEventOptions } from '@repo/api/query'
import { QueryClient, QueryClientProvider, useQuery } from '@tanstack/react-query'
import * as allure from 'allure-js-commons'
import { afterEach, expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'
import { page } from 'vitest/browser'

function EventConsumer({ client }: { client: ReturnType<typeof createClient> }) {
    const query = useQuery(
        getEventOptions({ client, path: { locale: 'ru', sourceId: 'browser-event' } }),
    )
    const title = query.data && 'event' in query.data ? query.data.event.title : 'Загрузка события'
    return <output>{title}</output>
}

afterEach(async () => {
    await cookieStore.delete({ name: 'mock-mode', path: '/' })
    await cookieStore.delete({ name: 'mock-scenario', path: '/' })
})

it('компонует сгенерированные Query options с настоящим React provider', async () => {
    await allure.labels(
        { name: 'layer', value: 'Component-front' },
        { name: 'feature', value: 'API codegen' },
        { name: 'story', value: 'Потребитель SDK в браузере' },
        { name: 'severity', value: 'normal' },
    )
    const event = fakeEventResponse()
    event.event.title = 'Browser Event'
    const client = createClient({ fetch: async () => Response.json(event) })
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    await render(
        <QueryClientProvider client={queryClient}>
            <EventConsumer client={client} />
        </QueryClientProvider>,
    )
    await expect.element(page.getByRole('status')).toHaveTextContent('Browser Event')
    queryClient.clear()
})

it('переключает cookie mock mode между запросами одного browser client', async () => {
    await allure.labels(
        { name: 'layer', value: 'Component-front' },
        { name: 'feature', value: 'API codegen' },
        { name: 'story', value: 'Runtime переключение generated mocks' },
        { name: 'severity', value: 'normal' },
    )
    const event = fakeEventResponse()
    event.event.title = 'Network Event'
    const fetch = vi
        .fn<typeof globalThis.fetch>()
        .mockImplementation(async () => Response.json(event))
    vi.stubGlobal('fetch', fetch)
    const client = createClient()
    const first = await getEvent({
        client,
        path: { locale: 'ru', sourceId: 'one' },
        throwOnError: true,
    })
    expect(first.data).toHaveProperty('event.title', 'Network Event')
    await cookieStore.set({ name: 'mock-mode', path: '/', sameSite: 'lax', value: 'true' })
    await cookieStore.set({ name: 'mock-scenario', path: '/', sameSite: 'lax', value: 'default' })
    const mocked = await getEvent({
        client,
        path: { locale: 'ru', sourceId: 'one' },
        throwOnError: true,
    })
    expect(mocked.response.headers.get('x-mock-mode')).toBe('true')
    expect(mocked.data).not.toStrictEqual(event)
    expect(fetch).toHaveBeenCalledTimes(1)
    await cookieStore.delete({ name: 'mock-mode', path: '/' })
    const last = await getEvent({
        client,
        path: { locale: 'ru', sourceId: 'one' },
        throwOnError: true,
    })
    expect(last.data).toHaveProperty('event.title', 'Network Event')
    expect(fetch).toHaveBeenCalledTimes(2)
})
