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

function pageNumber(value: CatalogSearch[string]) {
    if (typeof value !== 'string' || !/^\d+$/.test(value)) {
        return undefined
    }

    const number = Number(value)
    return number >= 1 && number <= 2_147_483_647 ? String(number) : undefined
}

function calendarDate(value: string) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value) || value.startsWith('0000-')) {
        return undefined
    }

    const timestamp = Date.parse(value)
    return Number.isFinite(timestamp) && new Date(timestamp).toISOString().startsWith(value)
        ? value
        : undefined
}

export function normalizeCatalogSearch(input: CatalogSearch): CatalogSearch {
    const values = catalogValues(input)
    const from = calendarDate(values.date_from)
    const to = calendarDate(values.date_to)
    const reversed = from !== undefined && to !== undefined && from > to
    const search = {
        ...input,
        ...values,
        date_from: reversed ? undefined : from,
        date_to: reversed ? undefined : to,
        available_only: values.available_only === 'true' ? 'true' : undefined,
        page: pageNumber(input.page),
        page_size: pageNumber(input.page_size),
    }
    return Object.fromEntries(
        Object.entries(search).filter(([, value]) => value !== undefined && value !== ''),
    )
}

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
