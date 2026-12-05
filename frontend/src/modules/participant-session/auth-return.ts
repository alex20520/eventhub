import type { Locale } from '#/i18n/messages'

import { isLocale } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { occupancySummaryHref } from '#/modules/management/occupancy-summary-href'
import {
    managementPage,
    participantHref,
    registrationCardHref,
    selectedStatus,
} from '#/modules/management/participant-query'
import { navigation } from '#/navigation/routes'

import 'server-only'

function cabinetSearch(query: string | undefined): string | null {
    const search = new URLSearchParams(query)

    for (const [key, value] of search) {
        const allowed =
            (key === 'period' && (value === 'current' || value === 'past')) ||
            (key === 'page' && /^[1-9]\d*$/.test(value) && Number(value) <= 2_147_483_647)

        if (!allowed || search.getAll(key).length !== 1) {
            return null
        }
    }
    return search.size > 0 ? `?${search}` : ''
}

function continuationPath(segments: string[]): string | null {
    const [resource, identifier, screen] = segments
    const allowedScenario =
        (resource === 'events' && screen === 'registration') ||
        (resource === 'event-registrations' && (screen === 'checkout' || screen === 'result')) ||
        (resource === 'cabinet' && identifier === 'event-registrations')

    if (
        segments.length !== 3 ||
        resource === undefined ||
        identifier === undefined ||
        screen === undefined ||
        !allowedScenario
    ) {
        return null
    }

    let id: string

    try {
        id = decodeURIComponent(resource === 'cabinet' ? screen : identifier)
    } catch {
        return null
    }

    if (id === '' || id === '.' || id === '..' || /[\s\p{Cc}/\\%?#@]/u.test(id)) {
        return null
    }

    return resource === 'cabinet'
        ? `/cabinet/${identifier}/${encodeURIComponent(id)}`
        : `/${resource}/${encodeURIComponent(id)}/${screen}`
}

/** Разрешены только известные маршруты продолжения без персональных параметров. */
export function authReturnPath(returnTo: string | string[] | undefined, locale: Locale): string {
    const fallback = localizedPath(navigation.catalog.href, locale)

    // Next уже декодировал параметр один раз. Повторное декодирование всего пути
    // могло бы превратить закодированные разделители в другой маршрут.
    if (
        typeof returnTo !== 'string' ||
        !returnTo.startsWith('/') ||
        returnTo.startsWith('//') ||
        /[#\\\s\p{Cc}]/u.test(returnTo)
    ) {
        return fallback
    }

    const [pathname = '', query] = returnTo.split('?')

    if (returnTo.split('?').length > 2) {
        return fallback
    }

    const segments = pathname.split('/')
    segments.shift()
    const prefix = segments[0]
    const targetLocale = isLocale(prefix) ? prefix : locale

    if (isLocale(prefix)) {
        segments.shift()
    }

    if (segments.length === 0 || (segments.length === 1 && segments[0] === '')) {
        if (query !== undefined) {
            return fallback
        }
        return localizedPath(navigation.catalog.href, targetLocale)
    }

    const [scope] = segments

    if (scope === 'management') {
        return summaryReturn(segments, query, targetLocale, fallback)
    }

    if (scope === 'organizer' || scope === 'admin') {
        return managementReturn(scope, segments, query, targetLocale, fallback)
    }

    if (segments.length === 1 && segments[0] === 'cabinet') {
        const search = cabinetSearch(query)
        return search === null
            ? fallback
            : localizedPath(`${navigation.cabinet.href}${search}`, targetLocale)
    }

    const path = continuationReturn(segments, query)
    return path === null ? fallback : localizedPath(path, targetLocale)
}

function summaryReturn(
    segments: string[],
    query: string | undefined,
    locale: Locale,
    fallback: string,
) {
    const [, resource, encodedId, screen] = segments

    if (
        segments.length !== 4 ||
        resource !== 'events' ||
        screen !== 'occupancy-summary' ||
        encodedId === undefined ||
        encodedId === '' ||
        query !== undefined
    ) {
        return fallback
    }

    let id: string

    try {
        id = decodeURIComponent(encodedId)
    } catch {
        return fallback
    }

    if (id === '.' || id === '..' || /[\s\p{Cc}/\\%?#@]/u.test(id)) {
        return fallback
    }
    return occupancySummaryHref(locale, id)
}

function continuationReturn(segments: string[], query: string | undefined) {
    const path = continuationPath(segments)
    const paymentReturn =
        query === 'paymentReturn=1' && path?.startsWith('/cabinet/event-registrations/')

    if (path === null || (query !== undefined && !paymentReturn)) {
        return null
    }

    return `${path}${paymentReturn ? '?paymentReturn=1' : ''}`
}

function workspaceReturn(
    scope: string,
    query: string | undefined,
    targetLocale: Locale,
    fallback: string,
) {
    const search = new URLSearchParams(query)
    const page = search.get('page')

    if (search.size === 0) {
        return localizedPath(`/${scope}`, targetLocale)
    }

    if (
        search.size !== 1 ||
        page === null ||
        !/^[1-9]\d*$/.test(page) ||
        Number(page) > 2_147_483_647
    ) {
        return fallback
    }
    return localizedPath(`/${scope}?${search}`, targetLocale)
}

function participantsReturn(
    scope: 'admin' | 'organizer',
    encodedId: string,
    query: string | undefined,
    targetLocale: Locale,
    fallback: string,
) {
    let id: string

    try {
        id = decodeURIComponent(encodedId)
    } catch {
        return fallback
    }

    if (id === '.' || id === '..' || /[\s\p{Cc}/\\%?#@]/u.test(id)) {
        return fallback
    }

    const search = new URLSearchParams(query)
    const status = search.get('status') ?? 'confirmed'
    const page = search.get('page') ?? '1'

    if (
        [...search.keys()].some(
            (k) => !['page', 'status'].includes(k) || search.getAll(k).length !== 1,
        ) ||
        status !== selectedStatus(status) ||
        !/^[1-9]\d*$/.test(page) ||
        Number(page) > 2_147_483_647
    ) {
        return fallback
    }
    return participantHref(scope, targetLocale, id, Number(page), status)
}

function managementReturn(
    scope: 'admin' | 'organizer',
    segments: string[],
    query: string | undefined,
    locale: Locale,
    fallback: string,
) {
    if (scope === 'admin' && segments.length === 3 && segments[1] === 'registrations') {
        return cardReturn(segments[2] ?? '', query, locale, fallback)
    }

    if (segments.length === 1) {
        return workspaceReturn(scope, query, locale, fallback)
    }

    const [, events, id, screen] = segments

    if (
        events === 'events' &&
        screen === 'participants' &&
        segments.length === 4 &&
        id !== undefined &&
        id !== ''
    ) {
        return participantsReturn(scope, id, query, locale, fallback)
    }
    return fallback
}

function cardReturn(id: string, query: string | undefined, locale: Locale, fallback: string) {
    if (!/^[\da-f]{8}-(?:[\da-f]{4}-){3}[\da-f]{12}$/i.test(id)) {
        return fallback
    }

    const search = new URLSearchParams(query)
    const raw = search.get('listPage') ?? '1'
    const page = search.get('page') ?? '1'
    const status = selectedStatus(search.get('status') ?? undefined)

    if (
        status === null ||
        raw !== String(managementPage(raw)) ||
        page !== String(managementPage(page)) ||
        [...search.keys()].some(
            (key) =>
                !['listPage', 'page', 'status'].includes(key) || search.getAll(key).length !== 1,
        )
    ) {
        return fallback
    }
    return registrationCardHref(locale, id, managementPage(raw), status, managementPage(page))
}
