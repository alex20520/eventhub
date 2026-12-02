import { getEvent, requestEmailCode } from '@repo/api'
import { createClient } from '@repo/api/client'
import { describe, expect, it, vi } from 'vitest'
import * as z from 'zod'

const event = {
    schemaVersion: 1,
    event: {
        sourceId: 'source/one',
        title: 'EventHub',
        description: 'Contract test',
        programmeItems: null,
        body: '',
        city: null,
        topic: null,
        endsAt: null,
        venue: null,
        amountMinor: 0,
        currency: null,
        registrationOpensAt: null,
        startsAt: '2026-11-20T12:00:00+03:00',
        timezone: 'Europe/Moscow',
        capacity: 20,
        availability: {
            availableSeats: 20,
            canRegister: true,
            reason: null,
            calculatedAt: '2026-11-19T12:00:00+03:00',
        },
        speakers: [],
    },
}

describe('сгенерированный клиент EventHub', () => {
    it('отправляет код на email и возвращает исходный ответ', async () => {
        const mockResponse = new Response(null, {
            status: 202,
            headers: { 'Content-Type': 'application/json' },
        })
        const client = createClient({ fetch: async () => mockResponse })
        const result = await requestEmailCode({ client, body: { email: 'user@example.test' } })

        expect(result.error).toBeUndefined()
        expect(result.data).toBeUndefined()
        expect(result.response).toBe(mockResponse)
    })

    it('использует один префикс /api/v1 и возвращает типизированные данные с исходным Response', async () => {
        const response = Response.json(event)
        const fetch = vi.fn<typeof globalThis.fetch>().mockResolvedValue(response)
        const client = createClient({ baseUrl: 'https://api.example.test/', fetch })
        const result = await getEvent({ client, path: { locale: 'ru', sourceId: 'source/one' } })

        const request = fetch.mock.calls[0]?.[0]
        const url = request instanceof Request ? request.url : request?.toString()
        expect(url).toBe('https://api.example.test/api/v1/ru/events/source%2Fone')
        expect(url).not.toContain('/api/v1/api/v1')
        expect(result.data).toStrictEqual(event)
        expect(result.error).toBeUndefined()
        expect(result.response).toBe(response)
    })

    it.each([
        {
            label: 'подставляет пустой список при отсутствующем необязательном speakers',
            properties: {},
            expected: [],
        },
        {
            label: 'сохраняет переданный непустой список speakers',
            properties: {
                speakers: [{ sourceId: 'speaker-one', position: 0, name: 'Anna', bio: null }],
            },
            expected: [{ sourceId: 'speaker-one', position: 0, name: 'Anna', bio: null }],
        },
    ])('$label', async ({ expected, properties }) => {
        const { speakers: _speakers, ...content } = event.event
        const client = createClient({
            fetch: async () => Response.json({ ...event, event: { ...content, ...properties } }),
        })
        const result = await getEvent({ client, path: { locale: 'ru', sourceId: 'source/one' } })

        expect(result.error).toBeUndefined()
        expect(result.data).toStrictEqual({ ...event, event: { ...content, speakers: expected } })
    })

    it.each([
        ['9999-12-31T23:59:59-12:00', '9999-12-31T23:59:59-12:00'],
        ['0001-01-01T00:00:00+14:00', '0001-01-01T00:00:00+14:00'],
        ['0001-01-01T00:00:00Z', '0001-01-01T00:00:00Z'],
        ['1900-01-01T00:00:00+05:30', '1900-01-01T00:00:00+05:30'],
        ['0001-01-01T00:00:00Z', '0001-01-01T00:00:00+00:00'],
        ['9999-12-31T12:00:00Z', '9999-12-31T15:00:00+03:00'],
    ])('сохраняет момент пункта %s при чтении ответа с датой %s', async (source, startsAt) => {
        const programmeItems = [{ id: 'boundary', startsAt, title: 'Доклад', description: null }]
        const client = createClient({
            fetch: async () =>
                Response.json({ ...event, event: { ...event.event, programmeItems } }),
        })
        const result = await getEvent({
            client,
            path: { locale: 'ru', sourceId: event.event.sourceId },
        })

        expect(result.error).toBeUndefined()

        if (!result.data || !('event' in result.data)) {
            throw new Error('Expected full event')
        }

        expect(result.data.event.programmeItems).toStrictEqual(programmeItems)
        expect(Date.parse(result.data.event.programmeItems![0]!.startsAt)).toBe(Date.parse(source))
    })

    it('отклоняет выход года пункта за диапазон RFC3339', async () => {
        const programmeItems = [
            {
                id: 'boundary',
                startsAt: '10000-01-01T11:59:59+00:00',
                title: 'Доклад',
                description: null,
            },
        ]
        const client = createClient({
            fetch: async () =>
                Response.json({ ...event, event: { ...event.event, programmeItems } }),
        })
        const result = await getEvent({
            client,
            path: { locale: 'ru', sourceId: event.event.sourceId },
        })

        expect(result.data).toBeUndefined()
        expect(result.error).toBeInstanceOf(z.ZodError)
        expect(result.error).toHaveProperty('issues.0.path', [
            'event',
            'programmeItems',
            0,
            'startsAt',
        ])
    })

    it('сохраняет прежний JSON-ответ 404 и бросает исключение по флагу', async () => {
        const error = { error: 'event_not_found' }
        const response = Response.json(error, { status: 404 })
        const client = createClient({ fetch: async () => response })
        const result = await getEvent({ client, path: { locale: 'ru', sourceId: 'missing' } })

        expect(result.data).toBeUndefined()
        expect(result.error).toStrictEqual(error)
        expect(result.response).toBe(response)
        const throwing = createClient({
            fetch: async () => Response.json(error, { status: 404 }),
        })
        await expect(
            getEvent({
                client: throwing,
                path: { locale: 'ru', sourceId: 'missing' },
                throwOnError: true,
            }),
        ).rejects.toStrictEqual(error)
    })

    it.each([
        { status: 200, body: { event: event.event }, missing: 'schemaVersion' },
        { status: 404, body: {}, missing: 'error' },
    ])(
        'отклоняет HTTP $status без обязательного поля $missing вместо подстановки значения по умолчанию',
        async ({ body, missing, status }) => {
            const client = createClient({
                fetch: async () => Response.json(body, { status }),
            })
            const result = await getEvent({ client, path: { locale: 'ru', sourceId: 'one' } })

            expect(result.data).toBeUndefined()
            expect(result.response?.status).toBe(status)
            expect(result.error).toBeInstanceOf(z.ZodError)
            expect(result.error).toHaveProperty(
                status === 200 ? 'issues.0.errors.0.0.path' : 'issues.0.path',
                [missing],
            )
            await expect(
                getEvent({ client, path: { locale: 'ru', sourceId: 'one' }, throwOnError: true }),
            ).rejects.toBeInstanceOf(z.ZodError)
        },
    )

    it('сохраняет точное нейтральное тело снятого события', async () => {
        const neutral = { schemaVersion: 1, status: 'unpublished' }
        const client = createClient({ fetch: async () => Response.json(neutral) })
        const result = await getEvent({ client, path: { locale: 'ru', sourceId: 'hidden' } })

        expect(result.error).toBeUndefined()
        expect(result.data).toStrictEqual(neutral)
        expect(result.data).not.toHaveProperty('event')
    })

    it('сохраняет status и полные снятые детали с сужением по event', async () => {
        const unpublished = {
            ...event,
            status: 'unpublished',
            event: {
                ...event.event,
                availability: {
                    ...event.event.availability,
                    canRegister: false,
                    reason: 'registration_closed',
                },
            },
        }
        const client = createClient({ fetch: async () => Response.json(unpublished) })
        const result = await getEvent({ client, path: { locale: 'ru', sourceId: 'hidden' } })

        expect(result.error).toBeUndefined()
        expect(result.data).toStrictEqual(unpublished)

        if (!result.data || !('event' in result.data)) {
            throw new Error('Expected full event details')
        }

        expect(result.data.event.sourceId).toBe(event.event.sourceId)
        expect(result.data.status).toBe('unpublished')
    })

    it.each([
        { status: 'unpublished' },
        { schemaVersion: 1 },
        { schemaVersion: 2, status: 'unpublished' },
        { schemaVersion: 1, status: 'unpublished', title: 'Private' },
        { status: 'unpublished', event: event.event },
        { schemaVersion: 2, status: 'unpublished', event: event.event },
        { schemaVersion: 1, status: 'published', event: event.event },
        { schemaVersion: 1, status: null, event: event.event },
        { schemaVersion: 1, status: 'unpublished', event: event.event, error: 'event_not_found' },
        { ...event, error: 'event_not_found' },
        { schemaVersion: 1, status: 'unpublished', error: 'event_not_found' },
        { error: 'event_not_found' },
    ])('отклоняет ответ 200 вне нейтрального и полного контрактов: %j', async (body) => {
        const client = createClient({ fetch: async () => Response.json(body) })
        const result = await getEvent({ client, path: { locale: 'ru', sourceId: 'hidden' } })

        expect(result.data).toBeUndefined()
        expect(result.error).toBeInstanceOf(z.ZodError)
    })
})

describe('примеры транспортных ответов по контракту', () => {
    it('возвращает CSV текстом без разбора JSON и сохраняет заголовки и исходный Response', async () => {
        const csv =
            'name;email;status;created_at\r\nИван;ivan@example.com;held;20.11.2026 12:00\r\n'
        const response = new Response(csv, {
            headers: {
                'Content-Type': 'text/csv; charset=UTF-8',
                'Content-Disposition': 'attachment; filename="participants.csv"',
            },
        })
        const json = vi.spyOn(response, 'json')
        const client = createClient({ fetch: async () => response })
        const result = await client.get({
            url: '/contract-fixtures/participants/export',
            validator: { response: z.string() },
        })

        expect(result.data).toBe(csv)
        expect(result.response).toBe(response)
        expect(result.response?.headers.get('content-disposition')).toContain('participants.csv')
        expect(json).not.toHaveBeenCalled()
    })

    it('не разбирает 204 как JSON', async () => {
        const response = new Response(null, { status: 204 })
        const json = vi.spyOn(response, 'json')
        const text = vi.spyOn(response, 'text')
        const client = createClient({ fetch: async () => response })
        const result = await client.delete({ url: '/contract-fixtures/registrations/one' })

        expect(result).toStrictEqual({ data: undefined, error: undefined, response })
        expect(json).not.toHaveBeenCalled()
        expect(text).not.toHaveBeenCalled()
    })
})
