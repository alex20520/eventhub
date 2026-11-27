import { createServer } from 'node:http'
import { setTimeout } from 'node:timers/promises'

function event(locale) {
    return {
        sourceId: 'catalog-one',
        title: locale === 'en' ? 'English event' : 'Русское событие',
        description: locale === 'en' ? '' : 'Русское описание',
        body: locale === 'en' ? 'English event body' : 'Подробный русский текст',
        programmeItems: [
            {
                id: 'registration',
                startsAt: '2026-12-11T02:30:00+03:00',
                title: 'Программа без перевода',
                description: 'Описание программы без перевода',
            },
        ],
        city: { code: 'moscow', name: locale === 'en' ? 'Moscow' : 'Москва' },
        topic: { code: 'frontend', name: locale === 'en' ? 'Frontend' : 'Фронтенд' },
        startsAt: '2026-12-10T23:30:00Z',
        endsAt: '2026-12-11T02:30:00Z',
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
            },
        ],
        venue: { name: 'Conference hall', address: '42 Main Street' },
    }
}

function fixtureDetails(id, locale) {
    const details = event(locale)
    details.sourceId = id

    if (id === 'catalog-programme') {
        details.programmeItems = [
            {
                id: 'opening',
                startsAt: '2026-12-11T10:00:00+03:00',
                title: 'Opening & keynote',
                description: 'How product development is changing',
            },
            {
                id: 'practice',
                startsAt: '2026-12-11T11:30:00+03:00',
                title: 'Practical session',
                description: 'Questions and answers',
            },
        ]
    }

    if (id === 'catalog-long') {
        details.title = 'Long title <literal> '.repeat(12)
        details.description = 'LongDescriptionWithoutSpaces'.repeat(15)
        details.body = 'Full body <literal>'
        details.venue = { name: 'LongVenueName'.repeat(30), address: 'LongAddress'.repeat(50) }
        details.city.name = 'LongCityName'.repeat(30)
        details.topic.name = 'LongTopicName'.repeat(30)
        details.speakers[0].name = 'LongSpeakerName'.repeat(15)
        details.speakers[0].bio = 'LongBiography'.repeat(50)
        details.programmeItems[0].description = 'LongProgrammeDescription'.repeat(20)
    }

    if (id === 'catalog-empty-texts') {
        details.description = ''
        details.body = ''
        details.programmeItems = []
        details.endsAt = null
        details.city = null
        details.topic = null
    }

    if (id === 'catalog-low-seats') {
        details.availability.availableSeats = 5
    }

    if (id === 'catalog-closed') {
        details.availability.availableSeats = 0
        details.availability.canRegister = false
        details.availability.reason = 'no_seats'
    }
    return details
}

function catalogItems(params, item) {
    if (
        params.get('query') === 'empty' ||
        (params.has('city') && params.get('city') !== item.city.code) ||
        (params.has('topic') && params.get('topic') !== item.topic.code)
    ) {
        return []
    }

    if (params.get('query') === 'reordered') {
        return [{ ...item, sourceId: 'catalog-low-seats' }, item]
    }

    return [item]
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

        if (url.searchParams.get('tag') === 'slow-filter') {
            await setTimeout(500)
        }

        if (url.searchParams.get('query') === 'slow') {
            item.sourceId = 'catalog-slow'
        }

        const items = catalogItems(url.searchParams, item)
        response.end(
            JSON.stringify({
                items,
                filters: { cities: [item.city], topics: [item.topic] },
                pagination: { page: 1, pageSize: 20, totalItems: items.length },
            }),
        )
    } else if (
        [
            'catalog-closed',
            'catalog-empty-texts',
            'catalog-long',
            'catalog-low-seats',
            'catalog-one',
            'catalog-programme',
            'catalog-slow',
        ].includes(id)
    ) {
        if (id === 'catalog-slow') {
            await setTimeout(2500)
        }

        response.end(
            JSON.stringify({
                schemaVersion: 1,
                event: fixtureDetails(id, url.searchParams.get('locale')),
            }),
        )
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
