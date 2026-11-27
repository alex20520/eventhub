import type { ReactElement } from 'react'

import type { Theme } from '../src/components/eventhub/theme'

import { useEffect } from 'react'

export function ThemeDecorator({ children, theme }: { children: ReactElement; theme: Theme }) {
    useEffect(() => {
        document.documentElement.dataset.theme = theme
    }, [theme])

    return children
}
