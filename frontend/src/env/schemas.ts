import { z } from 'zod'

const bffPathPattern = /^\/[\w.~-]+(?:\/[\w.~-]+)*$/iu

export const bffPathSchema = z.string().regex(bffPathPattern, {
    error: 'BFF path must start with `/` and must not contain a trailing slash, query, or fragment',
})

export const apiBaseUrlSchema = z
    .url()
    .refine((value) => !value.endsWith('/') && !value.includes('?') && !value.includes('#'), {
        error: 'API base URL must not contain a trailing slash, query, or fragment',
    })

export const bitrixAdminUrlSchema = z.url({ protocol: /^https?$/ }).refine((value) => {
    const url = URL.parse(value)
    return (
        url !== null &&
        !url.username &&
        !url.password &&
        !value.includes('?') &&
        !value.includes('#')
    )
})
