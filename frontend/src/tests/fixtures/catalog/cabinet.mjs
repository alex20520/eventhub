import { setTimeout } from 'node:timers/promises'

import { handleEmployeePreviewFixture } from './employee-preview.mjs'

const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const registrationId = '019b1000-0000-7000-8000-000000000003'
const groupId = '019b1000-0000-7000-8000-000000000004'
const colleagueId = '019b1000-0000-7000-8000-000000000005'
const expiresAt = '2099-12-10T12:00:00Z'

const recoveryCommands = new Map()
const revokedAssignments = new Set()

function cancellationSnapshot() {
    return {
        cancellation: {
            cancellationId: '019b1000-0000-7000-8000-000000000010',
            registrationId,
            groupId,
            status: 'cancelled',
            cancelledAt: '2099-12-10T11:45:00Z',
            actorId: ownerUserId,
            startsAtAtCancellation: expiresAt,
            refundWindow: 'less_than_24h',
        },
        financial: { status: 'not_required', reason: 'free_seat', payments: [], refunds: [] },
        refunds: [],
    }
}

function recoveryOwnerB(token) {
    return token?.startsWith('cabinet-recovery-owner-b-')
}

function sendError(response, status, code) {
    response.statusCode = status
    response.end(
        JSON.stringify({
            error: {
                code,
                message: 'SECRET foreign participant foreign@example.test',
                details: { email: 'foreign@example.test' },
                requestId: 'EH-REQ-000000000000000000000001',
            },
        }),
    )
}

function applyCancellationRecovery(place, token) {
    const succeeded = recoveryCommands.get(token)?.at(-1)?.status === 200

    if (!token?.startsWith('cabinet-recovery-return-') && !succeeded) {
        return
    }

    const accepted = succeeded || token.includes('-settled-')
    place.actions.cancel = {
        allowed: false,
        reason: accepted ? 'cancelled' : 'cancellation_closed',
        cutoffAt: place.actions.cancel.cutoffAt,
        financialConsequence: null,
    }

    if (accepted) {
        const { cancellation, financial } = cancellationSnapshot()
        Object.assign(place, { cancellation, financial, status: 'cancelled' })
    }
}

function registrationMode(token) {
    return token?.startsWith('cabinet-group-') || token === 'cabinet-event-representative'
        ? 'group'
        : 'self'
}

function registration(locale, token) {
    const title = locale === 'en' ? 'Cabinet event' : 'Событие кабинета'
    const place = {
        registrationId,
        groupId,
        eventId: 'cabinet-event',
        isGroupAuthor: true,
        participant: { name: 'Cabinet participant', email: 'cabinet@example.test' },
        event: {
            title: token === 'cabinet-owner-b' || recoveryOwnerB(token) ? 'Cabinet event B' : title,
            url: `/api/v1/${locale}/events/cabinet-event`,
            startsAt: '2099-12-10T12:00:00Z',
            endsAt: null,
            timezone: 'Europe/Moscow',
            published: true,
            lastReschedule: null,
        },
        status: 'confirmed',
        createdAt: '2099-12-01T10:00:00Z',
        holdExpiresAt: null,
        amountMinor: 0,
        currency: null,
        cancellation: null,
        financial: null,
        payment: null,
        refund: null,
        actions: {
            cancel: {
                allowed: true,
                reason: null,
                cutoffAt: '2099-12-10T11:45:00Z',
                financialConsequence: {
                    status: 'not_required',
                    reason: 'free_seat',
                    amountMinor: 0,
                    currency: null,
                },
            },
            pay: null,
        },
    }

    if (token?.startsWith('cabinet-place-')) {
        applyPlaceState(place, token)
    }

    applyPaymentResultState(place, token)

    if (token?.startsWith('cabinet-prototype')) {
        place.participant.name = 'Алексей Смирнов'
        place.event.title = 'EventHub Conf 2099'
        place.amountMinor = 490_000
        place.currency = 'RUB'

        if (token === 'cabinet-prototype-rescheduled') {
            place.event.lastReschedule = {
                oldStartsAt: '2099-12-10T10:00:00Z',
                newStartsAt: place.event.startsAt,
                oldTimezone: 'Europe/Moscow',
                newTimezone: place.event.timezone,
            }
        }
    }

    if (token?.startsWith('cabinet-event-')) {
        applyEventAccessState(place, token)
    }

    if (token === 'cabinet-group-member') {
        place.isGroupAuthor = false
    } else if (token?.startsWith('cabinet-group-')) {
        place.participant = { name: 'Colleague Alpha', email: 'colleague-a@example.test' }

        if (token === 'cabinet-group-checkout') {
            place.status = 'pending_payment'
            place.amountMinor = 10_000
            place.currency = 'RUB'
            place.holdExpiresAt = '2099-12-03T10:15:00Z'
            place.actions.pay = {
                allowed: true,
                reason: null,
                groupId,
                paymentVersion: 3,
                amountMinor: 20_000,
                currency: 'RUB',
                holdExpiresAt: place.holdExpiresAt,
                paymentStatusUrl: `/api/v1/registration-groups/${groupId}/payment-status`,
            }
        } else if (token === 'cabinet-group-paid') {
            applyPlaceState(place, 'cabinet-place-confirmed')
            place.isGroupAuthor = true
            place.payment[0].accountedAt = '2099-12-01T10:00:00Z'
        }
    }

    applyCancellationRecovery(place, token)
    place.registrationMode = place.isGroupAuthor ? registrationMode(token) : null

    return place
}

function applyPaymentResultState(place, token) {
    if (token !== 'cabinet-result-pending' && token !== 'cabinet-result-expired') {
        return
    }

    place.status = token === 'cabinet-result-expired' ? 'expired' : 'pending_payment'
    place.amountMinor = 9900
    place.currency = 'RUB'
    place.holdExpiresAt =
        token === 'cabinet-result-expired' ? '2026-01-01T12:15:00Z' : '2099-12-03T10:15:00Z'
}

function applyEventAccessState(place, token) {
    const status = {
        'cabinet-event-confirmed': 'confirmed',
        'cabinet-event-pending': 'pending_payment',
        'cabinet-event-cancelled': 'cancelled',
        'cabinet-event-expired': 'expired',
        'cabinet-event-representative': 'confirmed',
    }[token]
    place.status = status
    place.isGroupAuthor = token === 'cabinet-event-representative'
    place.eventId = 'cabinet-unpublished'
    place.event = {
        ...place.event,
        title: 'Русское название без перевода',
        url: place.event.url.replace('cabinet-event', place.eventId),
        startsAt: '2099-12-10T23:30:00Z',
        timezone: 'Asia/Kamchatka',
        published: false,
    }

    if (status === 'pending_payment') {
        place.holdExpiresAt = '2099-12-10T23:00:00Z'
        place.amountMinor = 12_500
        place.currency = 'RUB'
    }

    if (place.isGroupAuthor) {
        place.participant = { name: 'Colleague Alpha', email: 'colleague-a@example.test' }
    }
}

function registrationGroup(locale, token) {
    const place = registration(locale, token)
    const colleague = {
        ...place,
        registrationId: colleagueId,
        participant: { name: 'Colleague Beta', email: 'colleague-b@example.test' },
    }

    if (token === 'cabinet-group-paid') {
        applyPlaceState(colleague, 'cabinet-place-refund-failed')
        colleague.isGroupAuthor = true
    }

    return {
        groupId,
        eventId: place.eventId,
        registrationMode: registrationMode(token),
        isGroupAuthor: true,
        event: place.event,
        amountMinor: token === 'cabinet-group-checkout' ? 20_000 : place.amountMinor,
        currency: place.currency,
        holdExpiresAt: place.holdExpiresAt,
        seats: token?.startsWith('cabinet-group-') ? [place, colleague] : [place],
    }
}

function applyPlaceState(place, token) {
    place.isGroupAuthor = false

    if (token === 'cabinet-place-free') {
        return
    }

    place.amountMinor = 12_500
    place.currency = 'RUB'
    place.status = 'pending_payment'
    place.payment = [
        {
            paymentId: '019b1000-0000-7000-8000-000000000010',
            status: 'uncertain',
            amountMinor: 12_500,
            currency: 'RUB',
            capturedAt: null,
            accountedAt: null,
            signedSuccessReceivedAt: null,
            reviewStatus: 'open',
        },
    ]

    if (token === 'cabinet-place-expired') {
        place.status = 'expired'
    } else if (token === 'cabinet-place-confirmed') {
        place.status = 'confirmed'
        place.payment[0].status = 'succeeded'
        place.payment[0].reviewStatus = 'not_required'
    } else if (token === 'cabinet-place-refund-failed') {
        place.status = 'cancelled'
        place.payment[0].status = 'succeeded'
        place.payment[0].reviewStatus = 'refund_pending'
        place.refund = [
            {
                refundId: '019b1000-0000-7000-8000-000000000011',
                paymentId: place.payment[0].paymentId,
                status: 'failed',
                reason: 'cancelled_share',
                amountMinor: 12_500,
                currency: 'RUB',
            },
        ]
        place.financial = {
            status: 'refund_failed',
            reason: null,
            payments: place.payment,
            refunds: place.refund,
        }
    }
}

function revokeSession(response, token) {
    if (token === 'cabinet-revoke-error' || token === 'cabinet-revoke-expired') {
        sendError(
            response,
            token === 'cabinet-revoke-expired' ? 401 : 503,
            token === 'cabinet-revoke-expired' ? 'unauthorized' : 'unavailable',
        )
        return
    }

    response.statusCode = 204
    response.end()
}

function handleSession(request, response, token) {
    const roles = ['ROLE_PARTICIPANT']

    if (token === 'cabinet-management-admin') {
        roles.push('ROLE_ADMIN')
    } else if (token === 'cabinet-management-organizer') {
        roles.push('ROLE_ORGANIZER')
    }

    if (request.method === 'DELETE') {
        revokeSession(response, token)
    } else if (
        token === 'cabinet-expired' ||
        (token.startsWith('cabinet-recovery-expire-') && recoveryCommands.has(token))
    ) {
        sendError(response, 401, 'unauthorized')
    } else if (token === 'cabinet-identity-error') {
        sendError(response, 503, 'unavailable')
    } else {
        response.end(
            JSON.stringify({
                user: {
                    id:
                        ['cabinet-owner-b', 'cabinet-result-owner-b'].includes(token) ||
                        recoveryOwnerB(token)
                            ? '019b1000-0000-7000-8000-000000000002'
                            : ownerUserId,
                    email:
                        ['cabinet-owner-b', 'cabinet-result-owner-b'].includes(token) ||
                        recoveryOwnerB(token)
                            ? 'cabinet-b@example.test'
                            : 'cabinet@example.test',
                    roles,
                },
                expiresAt,
            }),
        )
    }
}

function handleNotFoundFixture(response, token, resource) {
    if (!token?.startsWith('cabinet-404-')) {
        return false
    }

    const expectedCode =
        resource === 'registrations' ? 'registration_not_found' : 'registration_group_not_found'

    if (token === 'cabinet-404-malformed') {
        response.statusCode = 404
        response.end(JSON.stringify({ error: { code: expectedCode } }))
    } else if (token === 'cabinet-404-invalid-json') {
        response.statusCode = 404
        response.end('{')
    } else if (token === 'cabinet-404-unknown') {
        sendError(response, 404, 'unknown_backend_error')
    } else if (token === 'cabinet-404-wrong-resource') {
        sendError(
            response,
            404,
            resource === 'registrations'
                ? 'registration_group_not_found'
                : 'registration_not_found',
        )
    } else {
        sendError(response, 404, expectedCode)
    }
    return true
}

function navigationItems(locale, token) {
    const periods = token === 'cabinet-navigation' ? ['past', 'current'] : ['past']
    const size = token === 'cabinet-navigation' ? 15 : 6
    return periods.flatMap((period, periodIndex) =>
        Array.from({ length: size }, (_, index) => {
            const place = registration(locale, token)
            const position = period === 'past' ? size - index - 1 : index
            place.registrationId = `019b1000-0000-7000-8000-${String(100 + periodIndex * size + index).padStart(12, '0')}`
            place.groupId = `019b1000-0000-7000-8001-${String(100 + periodIndex * size + index).padStart(12, '0')}`
            place.createdAt = new Date(Date.UTC(2099, 11, 1, 0, 0, size - position)).toISOString()
            place.event.startsAt = `${period === 'past' ? '2020' : '2099'}-12-${String(index + 1).padStart(2, '0')}T12:00:00Z`

            if (token === 'cabinet-navigation') {
                place.eventId = 'catalog-one'
                place.event.url = `/api/v1/${locale}/events/catalog-one`
                place.event.title =
                    position % 5 === 0
                        ? `${locale}: ${period}, page ${Math.floor(position / 5) + 1}`
                        : `${locale}: seat ${period}-${position}`
            } else if (position > 0) {
                place.event.title = `${locale}: seat ${position}`
            }
            return place
        }),
    )
}

function prototypeItems(locale, token) {
    const confirmed = registration(locale, token)
    const pending = structuredClone(confirmed)
    pending.registrationId = '019b1000-0000-7000-8000-000000000007'
    pending.groupId = '019b1000-0000-7000-8000-000000000006'
    pending.eventId = 'cabinet-pending'
    pending.event.url = `/api/v1/${locale}/events/${pending.eventId}`
    pending.event.title = 'Symfony, PostgreSQL и гонка за место'
    pending.event.startsAt = '2099-12-18T12:00:00Z'
    pending.event.lastReschedule = null
    pending.status = 'pending_payment'
    pending.holdExpiresAt = '2099-12-03T15:47:00Z'
    pending.actions.pay = {
        allowed: true,
        reason: null,
        groupId: pending.groupId,
        paymentVersion: 3,
        amountMinor: 980_000,
        currency: 'RUB',
        holdExpiresAt: pending.holdExpiresAt,
        paymentStatusUrl: `/api/v1/registration-groups/${pending.groupId}/payment-status`,
    }

    if (token === 'cabinet-prototype-member') {
        pending.registrationMode = null
        pending.isGroupAuthor = false
        pending.actions.pay = null
    }

    const third = structuredClone(confirmed)
    third.registrationId = '019b1000-0000-7000-8000-000000000008'
    third.groupId = '019b1000-0000-7000-8001-000000000008'
    third.eventId = 'cabinet-ai'
    third.event.url = `/api/v1/${locale}/events/${third.eventId}`
    third.event.title = 'AI в продуктовой разработке'
    third.event.startsAt = '2099-12-20T12:00:00Z'
    third.event.lastReschedule = null
    third.actions.cancel.allowed = false
    third.actions.cancel.reason = 'cancellation_closed'
    const past = structuredClone(third)
    past.registrationId = '019b1000-0000-7000-8000-000000000009'
    past.groupId = '019b1000-0000-7000-8001-000000000009'
    past.eventId = 'cabinet-past'
    past.event.url = `/api/v1/${locale}/events/${past.eventId}`
    past.event.title = 'Прошедшая конференция'
    past.event.startsAt = '2020-06-08T10:00:00Z'
    const cancelled = structuredClone(third)
    cancelled.registrationId = '019b1000-0000-7000-8000-000000000010'
    cancelled.groupId = '019b1000-0000-7000-8001-000000000010'
    cancelled.eventId = 'cabinet-cancelled'
    cancelled.event.url = `/api/v1/${locale}/events/${cancelled.eventId}`
    cancelled.event.title = 'Отменённая запись'
    cancelled.status = 'cancelled'
    cancelled.actions.cancel.reason = 'cancelled'
    return [past, confirmed, pending, third, cancelled]
}

function cabinetEventItems(locale, token) {
    if (token?.startsWith('cabinet-prototype')) {
        const items = prototypeItems(locale, token)

        if (token !== 'cabinet-prototype-member') {
            items[2].registrationMode = 'group'
            const colleague = structuredClone(items[2])
            colleague.registrationId = '019b1000-0000-7000-8000-000000000012'
            colleague.participant = { name: 'Коллега', email: 'colleague@example.test' }
            items.push(colleague)
            const cancelledColleague = items[4]
            cancelledColleague.registrationMode = colleague.registrationMode
            cancelledColleague.groupId = colleague.groupId
            cancelledColleague.eventId = colleague.eventId
            cancelledColleague.event = structuredClone(colleague.event)
            cancelledColleague.participant = {
                name: 'Отменённый коллега',
                email: 'cancelled-colleague@example.test',
            }
        }
        return items
    }

    if (token === 'cabinet-navigation' || token === 'cabinet-list-empty-page') {
        return navigationItems(locale, token)
    }

    if (token === 'cabinet-list-empty') {
        return []
    }

    if (token?.startsWith('cabinet-group-') && token !== 'cabinet-group-member') {
        return registrationGroup(locale, token).seats
    }

    return [registration(locale, token)]
}

function cabinetEventPeriod(item) {
    if (item.status === 'cancelled') {
        return 'cancelled'
    }

    return Date.parse(item.event.endsAt ?? item.event.startsAt) <= Date.now() ? 'past' : 'current'
}

function cabinetEventCards(items, period) {
    const seen = new Set()
    return items
        .filter((item) => cabinetEventPeriod(item) === period)
        .sort(
            (left, right) =>
                right.createdAt.localeCompare(left.createdAt) ||
                left.registrationId.localeCompare(right.registrationId),
        )
        .filter((item) => {
            const key = item.isGroupAuthor ? item.groupId : item.registrationId

            if (seen.has(key)) {
                return false
            }

            seen.add(key)

            return true
        })
}

async function handleCabinetEvents(response, url, token, locale) {
    if (token === 'cabinet-list-slow') {
        await setTimeout(2000)
    }

    if (token === 'cabinet-list-malformed') {
        response.end(JSON.stringify({ items: [], pagination: { totalItems: 0 } }))
        return
    }

    const period = url.searchParams.get('period') ?? 'current'
    const page = Number(url.searchParams.get('page') ?? '1')
    const pageSize = Number(url.searchParams.get('page_size') ?? '20')
    const validQuery =
        ['cancelled', 'current', 'past'].includes(period) &&
        Number.isInteger(page) &&
        page >= 1 &&
        page <= 2_147_483_647 &&
        Number.isInteger(pageSize) &&
        pageSize >= 1 &&
        pageSize <= 100 &&
        [...url.searchParams.keys()].every(
            (key) =>
                ['page', 'page_size', 'period'].includes(key) &&
                url.searchParams.getAll(key).length === 1,
        )

    if (!validQuery) {
        sendError(response, 422, 'invalid_registration_query')
        return
    }

    const allItems = cabinetEventItems(locale, token)
    const cards = cabinetEventCards(allItems, period)
    const items = cards.slice((page - 1) * pageSize, page * pageSize)
    const groups = {}

    for (const item of items) {
        const members = allItems.filter((member) => member.groupId === item.groupId)

        if (item.isGroupAuthor && item.registrationMode === 'group') {
            groups[item.groupId] = members
        }
    }

    response.end(
        JSON.stringify({
            items,
            pagination: { page, pageSize, totalItems: cards.length },
            groups,
            counts: Object.fromEntries(
                ['current', 'past', 'cancelled'].map((value) => [
                    value,
                    cabinetEventCards(allItems, value).length,
                ]),
            ),
            profile: {
                email:
                    token === 'cabinet-owner-b' ? 'cabinet-b@example.test' : 'cabinet@example.test',
                name: token?.startsWith('cabinet-prototype') ? 'Алексей Смирнов' : null,
            },
        }),
    )
}

async function handleList(response, url, token, locale) {
    if (token === 'cabinet-list-slow') {
        await setTimeout(2000)
    }

    if (token === 'cabinet-list-malformed') {
        response.end(JSON.stringify({ items: [], pagination: { totalItems: 0 } }))
        return
    }

    const page = Number(url.searchParams.get('page'))

    if (
        url.searchParams.get('period') === 'all' &&
        ['cabinet-list-empty-page', 'cabinet-navigation'].includes(token)
    ) {
        const items = navigationItems(locale, token)
        response.end(
            JSON.stringify({
                items,
                pagination: { page: 1, pageSize: 2_147_483_647, totalItems: items.length },
            }),
        )
        return
    }

    if (token?.startsWith('cabinet-prototype')) {
        const items = prototypeItems(locale, token)
        response.end(
            JSON.stringify({
                items,
                pagination: { page: 1, pageSize: 2_147_483_647, totalItems: 5 },
            }),
        )
        return
    }

    if (token === 'cabinet-navigation') {
        const period = url.searchParams.get('period')
        const validQuery =
            (period === 'current' || period === 'past') &&
            Number.isInteger(page) &&
            page >= 1 &&
            page <= 2_147_483_647 &&
            url.searchParams.get('page_size') === '20' &&
            url.searchParams.size === 3

        if (!validQuery) {
            sendError(response, 422, 'invalid_registration_query')
            return
        }

        const place = registration(locale, token)
        place.eventId = 'catalog-one'
        place.event.url = `/api/v1/${locale}/events/catalog-one`
        place.event.title = `${locale}: ${period}, page ${page}`
        response.end(
            JSON.stringify({
                items: page <= 3 ? [place] : [],
                pagination: { page, pageSize: 20, totalItems: 45 },
            }),
        )
        return
    }

    const emptyPeriod = token === 'cabinet-list-empty'
    const emptyPage = token === 'cabinet-list-empty-page' && page > 1
    const populatedTotalItems = emptyPage ? 21 : 1
    const totalItems = emptyPeriod ? 0 : populatedTotalItems
    response.end(
        JSON.stringify({
            items: emptyPeriod || emptyPage ? [] : [registration(locale, token)],
            pagination: { page, pageSize: 20, totalItems },
        }),
    )
}

function handleGroupRead(response, locale, token) {
    if (token === 'cabinet-group-member' || token === 'cabinet-result-owner-b') {
        sendError(response, 404, 'registration_group_not_found')
        return
    }

    if (token === 'cabinet-result-read-expired') {
        sendError(response, 401, 'unauthorized')
        return
    }

    const group = registrationGroup(locale, token)

    if (token === 'cabinet-result-mismatch') {
        group.groupId = '019b1000-0000-7000-8000-000000000099'
    }

    response.end(JSON.stringify({ group }))
}

async function handleRead(response, url, token, match) {
    const [, locale, resource, id] = match

    if (handleNotFoundFixture(response, token, resource)) {
        return
    }

    if (!token?.startsWith('cabinet-') || token === 'cabinet-read-expired') {
        sendError(response, 401, 'unauthorized')
    } else if (token === 'cabinet-read-error') {
        sendError(response, 503, 'unavailable')
    } else if (resource === 'cabinet-events') {
        await handleCabinetEvents(response, url, token, locale)
    } else if (resource === 'registrations' && id === undefined) {
        await handleList(response, url, token, locale)
    } else if (
        resource === 'registrations' &&
        (id === registrationId || token === 'cabinet-navigation')
    ) {
        response.end(
            JSON.stringify({
                registration: { ...registration(locale, token), registrationId: id },
            }),
        )
    } else if (
        resource === 'registrations' &&
        id === colleagueId &&
        (token === 'cabinet-group-free' || token === 'cabinet-group-paid')
    ) {
        response.end(JSON.stringify({ registration: registrationGroup(locale, token).seats[1] }))
    } else if (
        resource === 'event-registrations' &&
        (id === groupId || token === 'cabinet-navigation')
    ) {
        if (token === 'cabinet-result-owner-b') {
            sendError(response, 404, 'registration_group_not_found')
        } else if (token === 'cabinet-result-read-expired') {
            sendError(response, 401, 'unauthorized')
        } else if (
            (token?.startsWith('cabinet-group-') && token !== 'cabinet-group-member') ||
            token?.startsWith('cabinet-result-')
        ) {
            handleGroupRead(response, locale, token)
        } else {
            response.end(
                JSON.stringify({ registration: { ...registration(locale, token), groupId: id } }),
            )
        }
    } else if (resource === 'registration-groups' && id === groupId) {
        handleGroupRead(response, locale, token)
    } else {
        sendError(
            response,
            404,
            resource === 'registrations'
                ? 'registration_not_found'
                : 'registration_group_not_found',
        )
    }
}

async function createFixtureSession(request, response) {
    let body = ''

    for await (const chunk of request) {
        body += chunk
    }

    const { email } = JSON.parse(body)
    let token = 'cabinet-owner'

    if (/^cabinet-routes-[a-f0-9-]+@example\.test$/.test(email)) {
        token = email.split('@')[0]
    } else if (email === 'cabinet-employee-organizer@example.test') {
        token = 'cabinet-employee-organizer'
    } else if (/^cabinet-recovery-(?:return|owner-b)-[a-z0-9-]+@example\.test$/.test(email)) {
        token = email.split('@')[0]
    } else if (email === 'cabinet-result-pending@example.test') {
        token = 'cabinet-result-pending'
    } else if (email === 'cabinet-b@example.test') {
        token = 'cabinet-owner-b'
    }

    response.statusCode = 201
    response.end(JSON.stringify({ token, expiresAt }))
}

async function handleRecoveryFixture(request, response, url, token) {
    const journal = /^\/fixtures\/cancellation-commands\/(cabinet-recovery-[a-z0-9-]+)$/.exec(
        url.pathname,
    )

    if (journal && request.method === 'GET') {
        response.end(JSON.stringify(recoveryCommands.get(journal[1]) ?? []))
        return true
    }

    if (
        url.pathname === `/api/v1/registrations/${registrationId}/cancellation` &&
        request.method === 'POST' &&
        token?.startsWith('cabinet-recovery-')
    ) {
        const status = token.startsWith('cabinet-recovery-expire-') ? 401 : 200
        const commands = recoveryCommands.get(token) ?? []
        let body = ''

        for await (const chunk of request) {
            body += chunk
        }

        commands.push({ key: request.headers['idempotency-key'], status, body })
        recoveryCommands.set(token, commands)

        if (status === 401) {
            sendError(response, 401, 'unauthorized')
        } else {
            response.end(JSON.stringify(cancellationSnapshot()))
        }
        return true
    }
    return false
}

/** Фикстуры проверяют маршруты Next и generated SDK, а не авторизацию Symfony. */
export async function handleCabinetFixture(request, response, url) {
    const token = request.headers.authorization?.replace(/^Bearer /, '')

    if (handleEmployeePreviewFixture(request, response, url)) {
        return true
    }

    if (await handleRecoveryFixture(request, response, url, token)) {
        return true
    }

    const assignment = /^\/fixtures\/assignment\/(cabinet-assignment-[a-f0-9-]+)$/.exec(
        url.pathname,
    )
    if (assignment && ['POST', 'DELETE'].includes(request.method)) {
        if (request.method === 'POST') revokedAssignments.add(assignment[1])
        else revokedAssignments.delete(assignment[1])
        response.writeHead(204).end()
        return true
    }

    const adminList = url.pathname === '/api/v1/admin/events/cabinet-event/participants'
    if (url.pathname === `/api/v1/admin/registrations/${registrationId}/history`) {
        if (token !== 'cabinet-management-admin') {
            sendError(response, 403, 'forbidden')
        } else {
            const locale = url.searchParams.get('locale') ?? 'ru'
            const page = Number(url.searchParams.get('page') ?? 1)
            const place = registration(locale, token)
            place.isGroupAuthor = false
            place.participant = { name: 'Алексей Смирнов', email: 'a.smirnov@example.com' }
            place.event.title = 'EventHub Conf 2026'
            place.amountMinor = 490000
            place.currency = 'RUB'
            place.actions.cancel.financialConsequence = {
                status: 'full_refund',
                reason: null,
                amountMinor: 490000,
                currency: 'RUB',
            }
            place.payment = [
                {
                    paymentId: groupId,
                    status: 'succeeded',
                    amountMinor: 490000,
                    currency: 'RUB',
                    capturedAt: '2026-11-18T11:33:08Z',
                    accountedAt: '2026-11-18T11:35:10Z',
                    signedSuccessReceivedAt: '2026-11-18T11:35:09Z',
                    reviewStatus: 'not_required',
                },
            ]
            const timeline = Array.from({ length: 25 }, (_, index) => ({
                kind: index % 2 === 0 ? 'registration' : 'payment',
                historyId: `fact:${String(index).padStart(3, '0')}`,
                occurredAt: '2026-11-18T11:35:10Z',
                operationId: index % 2 === 0 ? registrationId : groupId,
                fromStatus: index === 0 ? null : index % 2 === 0 ? 'pending_payment' : 'pending',
                toStatus: index % 2 === 0 ? 'confirmed' : 'succeeded',
                actorId: index % 2 === 0 ? ownerUserId : null,
                capturedAt: index % 2 === 0 ? null : '2026-11-18T11:33:08Z',
                receivedAt: index % 2 === 0 ? null : '2026-11-18T11:35:09Z',
                amountMinor: index % 2 === 0 ? null : '490000',
                reason: null,
            }))
            response.end(
                JSON.stringify({
                    registration: place,
                    timeline: timeline.slice((page - 1) * 20, page * 20),
                    pagination: { page, pageSize: 20, totalItems: timeline.length },
                }),
            )
        }
        return true
    }
    if (adminList || url.pathname === '/api/v1/organizer/events/cabinet-event/participants') {
        if (
            (adminList
                ? token !== 'cabinet-management-admin'
                : token !== 'cabinet-owner' &&
                  token !== 'cabinet-management-organizer' &&
                  !token?.startsWith('cabinet-assignment-')) ||
            revokedAssignments.has(token)
        ) {
            sendError(response, 403, 'forbidden')
        } else {
            const place = registration('en', token)
            response.end(
                JSON.stringify({
                    event: {
                        ...place.event,
                        eventId: place.eventId,
                        capacity: 10,
                        occupiedSeats: 1,
                        availability: {
                            availableSeats: 9,
                            canRegister: true,
                            reason: null,
                            calculatedAt: expiresAt,
                        },
                        warning: null,
                        features: { occupancySummaryAvailable: false },
                    },
                    items: [
                        {
                            registrationId,
                            groupId,
                            eventId: place.eventId,
                            participantName: 'Management participant',
                            participantEmail: place.participant.email,
                            status: 'confirmed',
                            createdAt: place.createdAt,
                            holdExpiresAt: null,
                            amountMinor: 0,
                            currency: null,
                            payment: [],
                            refund: [],
                            financial: null,
                            actions: { cancel: null },
                        },
                    ],
                    pagination: {
                        page: Number(url.searchParams.get('page') ?? 1),
                        pageSize: 20,
                        totalItems: adminList ? 21 : 1,
                    },
                    calculatedAt: expiresAt,
                }),
            )
        }
        return true
    }

    if (url.pathname === '/api/v1/auth/email-codes' && request.method === 'POST') {
        response.statusCode = 202
        response.end()
        return true
    }

    if (url.pathname === '/api/v1/auth/sessions' && request.method === 'POST') {
        await createFixtureSession(request, response)
        return true
    }

    if (url.pathname === '/api/v1/auth/session' && token?.startsWith('cabinet-')) {
        handleSession(request, response, token)
        return true
    }

    if (url.pathname === '/api/v1/registrations' && request.method === 'POST') {
        sendError(response, 401, 'unauthorized')
        return true
    }

    const match =
        /^\/api\/v1\/(ru|en)\/me\/(registrations|registration-groups|event-registrations|cabinet-events)(?:\/([^/]+))?$/.exec(
            url.pathname,
        )

    if (!match || (match[2] === 'cabinet-events' && match[3] !== undefined)) {
        return false
    }

    await handleRead(response, url, token, match)
    return true
}
