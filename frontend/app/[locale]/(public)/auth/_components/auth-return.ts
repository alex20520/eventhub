import type { Locale } from '#/i18n/messages'

import { isLocale } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'

import 'server-only'

/** Resolve only the registration and payment continuations defined for auth. */
export function authReturnPath(returnTo: string | string[] | undefined, locale: Locale): string {
    const fallback = localizedPath('/', locale)

    // Next has already decoded the query parameter once. Never decode the whole
    // path again: encoded separators, queries and nested escapes are not routes.
    if (
        typeof returnTo !== 'string' ||
        !returnTo.startsWith('/') ||
        returnTo.startsWith('//') ||
        /[?#\\]/.test(returnTo)
    ) {
        return fallback
    }

    const segments = returnTo.split('/')
    segments.shift()
    const prefix = segments[0]
    const targetLocale = isLocale(prefix) ? prefix : locale

    if (isLocale(prefix)) {
        segments.shift()
    }

    if (segments.length === 0 || (segments.length === 1 && segments[0] === '')) {
        return localizedPath('/', targetLocale)
    }

    const [resource, identifier, screen] = segments
    const allowedScenario =
        (resource === 'events' && screen === 'registration') ||
        (resource === 'registration-groups' && (screen === 'checkout' || screen === 'result'))

    if (
        segments.length !== 3 ||
        resource === undefined ||
        screen === undefined ||
        !allowedScenario
    ) {
        return fallback
    }

    let id: string

    try {
        id = decodeURIComponent(identifier ?? '')
    } catch {
        return fallback
    }

    if (id === '' || id === '.' || id === '..' || /[\s\p{Cc}/\\%?#@]/u.test(id)) {
        return fallback
    }

    return localizedPath(`/${resource}/${encodeURIComponent(id)}/${screen}`, targetLocale)
}
