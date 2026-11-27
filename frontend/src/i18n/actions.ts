'use server'

import { cookies } from 'next/headers'
import { redirect } from 'next/navigation'

import { isLocale, localeCookieName } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'

export async function setLocale(locale: string, returnTo: string) {
    if (!isLocale(locale)) {
        return
    }

    const store = await cookies()
    store.set(localeCookieName, locale, {
        httpOnly: true,
        maxAge: 60 * 60 * 24 * 365,
        path: '/',
        sameSite: 'lax',
    })
    redirect(localizedPath(returnTo, locale))
}
