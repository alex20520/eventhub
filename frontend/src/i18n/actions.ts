'use server'

import { cookies } from 'next/headers'

import { isLocale, localeCookieName } from './messages'

export async function setLocale(locale: string) {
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
}
