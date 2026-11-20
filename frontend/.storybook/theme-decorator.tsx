import type { ReactElement } from 'react'

import { useEffect } from 'react'

import type { Theme } from '../src/components/eventhub/theme'

export function ThemeDecorator({ children, theme }: { children: ReactElement; theme: Theme }) {
    useEffect(() => {
        document.documentElement.dataset.theme = theme
    }, [theme])

    return children
}
