import type { Locale } from '#/i18n/messages'

import { zErrorResponse } from '@repo/api/schemas'
import { redirect } from 'next/navigation'
import { connection } from 'next/server'

import { localizedPath } from '#/i18n/paths'
import { authReturnPath } from '#/modules/participant-session/auth-return'
import { navigation } from '#/navigation/routes'
import { CabinetSessionError, getParticipantCabinet } from '#/server/cabinet-adapter'

import 'server-only'

export function cabinetAuthHref(locale: Locale, returnPath: string, requireVerification = false) {
    const search = new URLSearchParams({ returnTo: authReturnPath(returnPath, locale) })

    if (requireVerification) {
        search.set('reauth', '1')
    }
    return `${localizedPath(navigation.auth.href, locale)}?${search}`
}

export async function readCabinetRoute<T>(
    locale: Locale,
    returnPath: string,
    read: (cabinet: Awaited<ReturnType<typeof getParticipantCabinet>>) => Promise<{
        data?: T
        error?: unknown
        response?: Response
    }>,
    notFoundCode?:
        | 'forbidden'
        | 'registration_group_not_found'
        | 'registration_not_found'
        | readonly string[],
): Promise<
    | { code?: string; ownerUserId: string | undefined; status: 'failed' | 'unavailable' }
    | { data: T; ownerUserId: string; status: 'ready' }
> {
    await connection()
    let unauthorized: boolean
    let ownerUserId: string | undefined

    try {
        const cabinet = await getParticipantCabinet()
        ownerUserId = cabinet.ownerUserId
        const result = await read(cabinet)
        unauthorized = result.response?.status === 401

        if (
            result.response?.status === 200 &&
            result.error === undefined &&
            result.data !== undefined
        ) {
            return { status: 'ready', data: result.data, ownerUserId }
        }

        if (
            (result.response?.status === 404 || result.response?.status === 403) &&
            notFoundCode !== undefined
        ) {
            const error = zErrorResponse.safeParse(result.error)

            if (
                error.success &&
                (typeof notFoundCode === 'string'
                    ? error.data.error.code === notFoundCode
                    : notFoundCode.includes(error.data.error.code))
            ) {
                return { status: 'unavailable', ownerUserId, code: error.data.error.code }
            }
        }
    } catch (error) {
        unauthorized = error instanceof CabinetSessionError && error.status === 401
    }

    if (unauthorized) {
        redirect(cabinetAuthHref(locale, returnPath, true))
    }
    return { status: 'failed', ownerUserId }
}
