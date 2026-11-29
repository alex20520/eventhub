export type CatalogSearch = Record<string, string | string[] | undefined>

export const editableParams = [
    'query',
    'city',
    'topic',
    'date_from',
    'date_to',
    'available_only',
] as const

export type CatalogValues = Record<(typeof editableParams)[number], string>

export function catalogValues(search: CatalogSearch): CatalogValues {
    return Object.fromEntries(
        editableParams.map((name) => [name, typeof search[name] === 'string' ? search[name] : '']),
    ) as CatalogValues
}

export function catalogHref(
    pathname: string,
    search: CatalogSearch,
    values: CatalogValues,
    resetPage = true,
) {
    const params = new URLSearchParams()

    for (const [name, value] of Object.entries(search)) {
        if (editableParams.some((key) => key === name) || (resetPage && name === 'page')) {
            continue
        }

        for (const item of typeof value === 'string' ? [value] : (value ?? [])) {
            params.append(name, item)
        }
    }

    for (const name of editableParams) {
        if (values[name] !== '' && (name !== 'available_only' || values[name] === 'true')) {
            params.set(name, values[name])
        }
    }

    const query = params.toString()
    return `${pathname}${query ? `?${query}` : ''}`
}
