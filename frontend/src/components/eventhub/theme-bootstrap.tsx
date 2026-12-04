'use client'

import { useServerInsertedHTML } from 'next/navigation'
import { useRef } from 'react'

import { themeInitScript } from '#/components/eventhub/theme'

export function ThemeBootstrap() {
    // Потоковый SSR может запрашивать вставки повторно при раскрытии Suspense.
    const inserted = useRef(false)
    useServerInsertedHTML(() => {
        if (inserted.current) {
            return null
        }

        inserted.current = true
        return <script>{themeInitScript}</script>
    })
    return null
}
