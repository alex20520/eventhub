import type {
    GroupPaymentRequest,
    ListMyRegistrationsPath,
    ListMyRegistrationsQuery,
} from '@repo/api'

import type { CabinetPeriod } from '#/modules/cabinet/list'
import type { SessionCookies } from '#/server/participant-session'

import {
    cancelRegistration,
    createGroupPayment,
    exportAdminParticipants,
    exportOrganizerParticipants,
    getEmployeeOccupancySummary,
    getGroupPaymentStatus,
    getMyActiveEventRegistration,
    getMyEventRegistration,
    getMyRegistration,
    getMyRegistrationGroup,
    getRegistrationHistory,
    listAdminEvents,
    listAdminParticipants,
    listCabinetEvents,
    listMyRegistrations,
    listOrganizerEvents,
    listOrganizerParticipants,
} from '@repo/api'
import { cookies } from 'next/headers'

import { CABINET_PAGE_SIZE } from '#/constants/cabinet'
import {
    getParticipantSessionWithToken,
    participantClient,
    readParticipantSessionToken,
} from '#/server/participant-session'

import 'server-only'

type Locale = ListMyRegistrationsPath['locale']

export class CabinetSessionError extends Error {
    readonly status: 401 | 409 | 502
    readonly code: 'identity_unavailable' | 'session_context_changed' | 'unauthorized'

    constructor(status: CabinetSessionError['status'], code: CabinetSessionError['code']) {
        super(code)
        this.name = 'CabinetSessionError'
        this.status = status
        this.code = code
    }
}

export async function getParticipantCabinet({
    ownerUserId,
    store,
}: { ownerUserId?: string; store?: SessionCookies } = {}) {
    const token = readParticipantSessionToken(store ?? (await cookies()))

    if (token === null) {
        throw new CabinetSessionError(401, 'unauthorized')
    }

    const session = await getParticipantSessionWithToken(token)

    if (session.response?.status === 401) {
        throw new CabinetSessionError(401, 'unauthorized')
    }

    if (session.response?.status !== 200 || session.error !== undefined) {
        throw new CabinetSessionError(502, 'identity_unavailable')
    }

    if (ownerUserId !== undefined && session.data.user.id !== ownerUserId) {
        throw new CabinetSessionError(409, 'session_context_changed')
    }

    // Cookie читается один раз: проверка личности и бизнес-операция используют один Bearer.
    const client = await participantClient(token)

    return {
        ownerUserId: session.data.user.id,
        getEmployeeOccupancySummary: async (sourceId: string) =>
            getEmployeeOccupancySummary({ client, path: { sourceId } }),
        getRegistrationHistory: async (registrationId: string, locale: Locale, page: number) =>
            getRegistrationHistory({
                client,
                path: { registrationId },
                query: { locale, page, page_size: 20 },
            }),
        listManagementEvents: async (
            scope: 'admin' | 'organizer',
            locale: Locale,
            page: number,
        ) => {
            const read = scope === 'organizer' ? listOrganizerEvents : listAdminEvents
            return read({ client, query: { locale, page, page_size: 20 } })
        },
        exportParticipants: async (
            scope: 'admin' | 'organizer',
            sourceId: string,
            status: string,
            signal: AbortSignal,
        ) => {
            const download =
                scope === 'organizer' ? exportOrganizerParticipants : exportAdminParticipants
            return download({
                client,
                path: { sourceId },
                query: { status },
                signal,
                headers: { 'Accept-Encoding': 'identity' },
            })
        },
        listManagementParticipants: async (
            scope: 'admin' | 'organizer',
            sourceId: string,
            locale: Locale,
            page: number,
            status: string,
        ) => {
            const read = scope === 'organizer' ? listOrganizerParticipants : listAdminParticipants
            return read({
                client,
                path: { sourceId },
                query: { locale, page, page_size: 20, status },
            })
        },
        listEvents: async (locale: Locale, query: { page: number; period: CabinetPeriod }) =>
            listCabinetEvents({
                client,
                path: { locale },
                query: { period: query.period, page: query.page, page_size: CABINET_PAGE_SIZE },
            }),
        getOwnActiveEventRegistration: async (eventId: string) =>
            getMyActiveEventRegistration({ client, path: { eventId } }),
        listRegistrations: async (
            locale: Locale,
            query: Pick<ListMyRegistrationsQuery, 'page' | 'period'> = {},
        ) =>
            listMyRegistrations({
                client,
                path: { locale },
                query: {
                    page: query.page ?? 1,
                    period: query.period ?? 'current',
                    page_size: CABINET_PAGE_SIZE,
                },
            }),
        getRegistration: async (locale: Locale, registrationId: string) =>
            getMyRegistration({ client, path: { locale, registrationId } }),
        getRegistrationGroup: async (locale: Locale, groupId: string) =>
            getMyRegistrationGroup({ client, path: { locale, groupId } }),
        getEventRegistration: async (locale: Locale, groupId: string) =>
            getMyEventRegistration({ client, path: { locale, groupId } }),
        getGroupPaymentStatus: async (groupId: string) =>
            getGroupPaymentStatus({ client, path: { groupId } }),
        createGroupPayment: async (groupId: string, body: GroupPaymentRequest, key: string) =>
            createGroupPayment({
                client,
                path: { groupId },
                body,
                headers: { 'Idempotency-Key': key },
            }),
        cancelRegistration: async (registrationId: string, idempotencyKey: string) =>
            cancelRegistration({
                client,
                path: { registrationId },
                headers: { 'Idempotency-Key': idempotencyKey },
            }),
    }
}
