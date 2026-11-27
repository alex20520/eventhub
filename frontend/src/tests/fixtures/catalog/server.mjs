import { createServer } from 'node:http'
import { setTimeout } from 'node:timers/promises'

function event(locale) {
    return {
        sourceId: 'catalog-one',
        title: locale === 'en' ? 'English event' : 'Русское событие',
        titleEn: 'English event',
        description: locale === 'en' ? '' : 'Русское описание',
        descriptionEn: '',
        programme: 'Программа без перевода',
        startsAt: '2026-12-10T23:30:00Z',
        timezone: 'Europe/Moscow',
        capacity: 120,
        amountMinor: 150_000,
        currency: 'RUB',
        registrationOpensAt: null,
        availability: {
            availableSeats: 100,
            canRegister: true,
            reason: null,
            calculatedAt: '2026-11-26T12:00:00Z',
        },
        speakers: [
            {
                sourceId: 'speaker',
                position: 0,
                name: 'Anna',
                bio: 'Биография без перевода',
                bioRu: 'Биография без перевода',
                bioEn: null,
            },
        ],
        venue: { name: 'Conference hall', address: '42 Main Street' },
    }
}

createServer(async (request, response) => {
    const url = new URL(request.url, 'http://localhost')
    response.setHeader('Content-Type', 'application/json')
    response.setHeader('Cache-Control', 'private, no-store')
    const id = decodeURIComponent(url.pathname.split('/').at(-1))

    if (url.pathname === '/health') {
        response.end('{}')
    } else if (url.pathname === '/api/v1/events') {
        const item = event(url.searchParams.get('locale'))

        if (url.searchParams.get('query') === 'slow') {
            item.sourceId = 'catalog-slow'
        }

        const items = url.searchParams.get('query') === 'empty' ? [] : [item]
        response.end(
            JSON.stringify({
                items,
                pagination: { page: 1, pageSize: 20, totalItems: items.length },
            }),
        )
    } else if (id === 'catalog-one' || id === 'catalog-slow' || id === 'catalog-programme') {
        if (id === 'catalog-slow') {
            await setTimeout(2500)
        }

        const details = event(url.searchParams.get('locale'))

        if (id === 'catalog-programme') {
            details.programme =
                '10:00 - Opening & keynote\nHow product development is changing\n11:30 - Practical session\nQuestions and answers'
        }

        response.end(JSON.stringify({ schemaVersion: 1, event: details }))
    } else if (id === 'catalog-error') {
        response.statusCode = 503
        response.end('{}')
    } else if (id === 'catalog-unpublished') {
        response.end(JSON.stringify({ schemaVersion: 1, status: 'unpublished' }))
    } else if (id === 'catalog-private') {
        response.end(
            JSON.stringify({
                schemaVersion: 1,
                status: 'unpublished',
                event: { ...event('en'), title: 'PRIVATE SECRET', description: 'PRIVATE DETAILS' },
            }),
        )
    } else {
        response.statusCode = 404
        response.end(JSON.stringify({ error: 'event_not_found' }))
    }
}).listen(4101, '127.0.0.1')
