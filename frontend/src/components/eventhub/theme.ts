export const themeStorageKey = 'eventhub:theme'

export type Theme = 'dark' | 'light'

export function isTheme(value: string | null | undefined): value is Theme {
    return value === 'light' || value === 'dark'
}

/**
 * Runs before hydration to apply the saved theme (or the OS preference) without a flash of the
 * wrong theme. Kept inline to avoid an extra request.
 */
export const themeInitScript = `
(function () {
    try {
        var theme = window.localStorage.getItem('${themeStorageKey}')
        if (theme !== 'light' && theme !== 'dark') {
            theme = window.matchMedia('(prefers-color-scheme: dark)').matches
                ? 'dark'
                : 'light'
        }
        document.documentElement.dataset.theme = theme
    } catch (error) {
        document.documentElement.dataset.theme = 'light'
    }
})()
`

export function applyTheme(theme: Theme) {
    document.documentElement.dataset.theme = theme
    globalThis.localStorage.setItem(themeStorageKey, theme)
}
