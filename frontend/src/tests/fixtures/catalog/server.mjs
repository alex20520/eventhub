import { createServer } from 'node:http'
import { setTimeout } from 'node:timers/promises'

import { handleCabinetFixture } from './cabinet.mjs'
import { handleOwnEventBooking } from './own-event-booking.mjs'
import { handlePaymentResultFixture } from './payment-result.mjs'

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

function handleCabinetEventAccess(request, response, id, locale) {
    if (id !== 'cabinet-unpublished') {
        return false
    }

    // Явные ответы API проверяют передачу общей сессии, а не права Symfony.
    const token = request.headers.authorization?.replace(/^Bearer /, '')
    const fullDetails = ['cabinet-event-confirmed', 'cabinet-event-pending'].includes(token)
    response.end(
        JSON.stringify(
            fullDetails
                ? {
                      schemaVersion: 1,
                      status: 'unpublished',
                      event: {
                          ...event(locale),
                          sourceId: id,
                          title: 'Русское название без перевода',
                          body: 'Full details allowed by the event API',
                          startsAt: '2099-12-10T23:30:00Z',
                          endsAt: null,
                          timezone: 'Asia/Kamchatka',
                          availability: {
                              availableSeats: 0,
                              canRegister: false,
                              reason: 'registration_closed',
                              calculatedAt: '2026-12-02T12:00:00Z',
                          },
                      },
                  }
                : { schemaVersion: 1, status: 'unpublished' },
        ),
    )
    return true
}

async function handleParticipantFixture(request, response, url, id, locale) {
    return (
        handleOwnEventBooking(request, response, url) ||
        handlePaymentResultFixture(request, response, url) ||
        (await handleCabinetFixture(request, response, url)) ||
        handleCabinetEventAccess(request, response, id, locale)
    )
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

async function catalogListItem(locale, params) {
    const item = event(locale)

    if (params.get('tag') === 'slow-filter') {
        await setTimeout(500)
    }

    if (params.get('query') === 'slow') {
        item.sourceId = 'catalog-slow'
    }
    return item
}

async function delayedFixtureDetails(id, locale) {
    if (id === 'catalog-slow') {
        await setTimeout(2500)
    }
    return fixtureDetails(id, locale)
}

function participantSession(request, response) {
    // Эта фикстура проверяет транспорт Identity, а не авторизацию ресурсов Symfony.
    const token = request.headers.authorization?.replace(/^Bearer /, '')
    const owner = token === 'private-owner-one' ? 'one' : 'two'
    const identity = {
        user: {
            id: `019b1000-0000-7000-8000-00000000000${owner === 'one' ? '1' : '2'}`,
            email: `private-${owner}@example.test`,
            roles: ['ROLE_PARTICIPANT'],
        },
        expiresAt: '2099-01-01T00:00:00Z',
    }
    const privateExtras = {
        name: 'Private participant name',
        amountMinor: '918273645',
        paymentUrl: 'https://gateway.example.test/private-payment',
    }

    if (request.method === 'GET' && ['private-owner-one', 'private-owner-two'].includes(token)) {
        response.end(JSON.stringify({ ...identity, ...privateExtras, token }))
    } else {
        response.statusCode = token === 'private-unavailable' ? 503 : 401
        response.end(
            JSON.stringify({
                error: {
                    code: 'unauthorized',
                    message: 'private-one@example.test',
                    details: { ...privateExtras, token },
                },
            }),
        )
    }
}

createServer(async (request, response) => {
    const url = new URL(request.url, 'http://localhost')
    response.setHeader('Content-Type', 'application/json')
    response.setHeader('Cache-Control', 'private, no-store')
    const eventPath = /^\/api\/v1\/(ru|en)\/events(?:\/([^/]+))?$/.exec(url.pathname)
    const locale = eventPath?.[1]
    const id = eventPath?.[2] === undefined ? null : decodeURIComponent(eventPath[2])

    if (await handleParticipantFixture(request, response, url, id, locale)) {
        return
    }

    if (url.pathname === '/health') {
        response.end('{}')
    } else if (url.pathname === '/api/v1/auth/session') {
        participantSession(request, response)
    } else if (eventPath && id === null) {
        const item = await catalogListItem(locale, url.searchParams)

        const items = catalogItems(url.searchParams, item)
        response.end(
            JSON.stringify({
                items,
                filters: { cities: [item.city], topics: [item.topic] },
                pagination: { page: 1, pageSize: 20, totalItems: items.length },
            }),
        )
    } else if (
        eventPath &&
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
        response.end(
            JSON.stringify({
                schemaVersion: 1,
                event: await delayedFixtureDetails(id, locale),
            }),
        )
    } else if (eventPath && id === 'catalog-error') {
        response.statusCode = 503
        response.end('{}')
    } else if (eventPath && id === 'catalog-unpublished') {
        response.end(JSON.stringify({ schemaVersion: 1, status: 'unpublished' }))
    } else if (eventPath && id === 'catalog-private') {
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
