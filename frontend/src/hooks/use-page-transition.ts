'use client'

import { useEffectEvent, useLayoutEffect } from 'react'

export function usePageTransition(
    type: 'pagehide' | 'pageshow',
    listener: (event: PageTransitionEvent) => void,
) {
    const onTransition = useEffectEvent(listener)

    // Подписка нужна до показа приватного дерева; bfcache не запускает очистку эффектов React.
    useLayoutEffect(() => {
        const transition = (event: PageTransitionEvent) => onTransition(event)

        globalThis.addEventListener(type, transition)
        return () => globalThis.removeEventListener(type, transition)
    }, [type])
}
