'use client'

import type { Theme } from '#/components/eventhub/theme'
import type { Messages } from '#/i18n/messages'

import { MoonIcon, SunIcon } from 'lucide-react'
import { useSyncExternalStore } from 'react'

import { headerIconButtonVariants } from '#/components/eventhub/site-header-variants'
import { applyTheme } from '#/components/eventhub/theme'

function subscribeToTheme(onChange: () => void) {
    const observer = new MutationObserver(onChange)
    observer.observe(document.documentElement, { attributeFilter: ['data-theme'] })
    return () => observer.disconnect()
}

function readTheme(): Theme {
    return document.documentElement.dataset.theme === 'dark' ? 'dark' : 'light'
}

export function ThemeToggle({ labels }: { labels: Messages['shell'] }) {
    const theme = useSyncExternalStore(subscribeToTheme, readTheme, () => 'light')

    const next = theme === 'dark' ? 'light' : 'dark'

    return (
        <button
            aria-label={next === 'dark' ? labels.themeToDark : labels.themeToLight}
            className={headerIconButtonVariants()}
            type="button"
            onClick={() => applyTheme(next)}
        >
            {theme === 'dark' ? (
                <SunIcon aria-hidden="true" className="size-5" strokeWidth={1.8} />
            ) : (
                <MoonIcon aria-hidden="true" className="size-5" strokeWidth={1.8} />
            )}
        </button>
    )
}
