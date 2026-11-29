'use client'

import type { Locale } from '#/i18n/messages'

import { useEffect } from 'react'

import { isTheme, themeStorageKey } from '#/components/eventhub/theme'
import { isLocale } from '#/i18n/messages'

/** Keep document attributes in sync when Next replaces a localized root layout. */
export function DocumentSettings({ locale }: { locale: Locale }) {
    useEffect(() => {
        const root = document.documentElement

        const synchronize = () => {
            // Outgoing and incoming roots can overlap. Both must follow the
            // active URL, even when React releases the old html singleton later.
            const prefix = globalThis.location.pathname.split('/')[1]
            const activeLocale = isLocale(prefix) ? prefix : locale

            if (root.lang !== activeLocale) {
                root.lang = activeLocale
            }

            if (!isTheme(root.dataset.theme)) {
                try {
                    const saved = globalThis.localStorage.getItem(themeStorageKey)
                    const systemTheme = globalThis.matchMedia('(prefers-color-scheme: dark)')
                        .matches
                        ? 'dark'
                        : 'light'
                    root.dataset.theme = isTheme(saved) ? saved : systemTheme
                } catch {
                    root.dataset.theme = 'light'
                }
            }
        }

        synchronize()
        const observer = new MutationObserver(synchronize)
        observer.observe(root, { attributes: true, attributeFilter: ['lang', 'data-theme'] })
        return () => observer.disconnect()
    }, [locale])

    return null
}
