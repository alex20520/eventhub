import type { MyRegistrationsResponse } from '@repo/api'

import type { Locale } from '#/i18n/messages'
import type { CabinetPeriod } from '#/modules/cabinet/list'

import { localizedPath } from '#/i18n/paths'
import { navigation } from '#/navigation/routes'

type SearchParams = Record<string, string | string[] | undefined>

const maxPage = 2_147_483_647

export function readCabinetNavigation(locale: Locale, search: SearchParams) {
    const query = new URLSearchParams()
    const rawPeriod = search.period
    const rawPage = search.page
    const period: CabinetPeriod = rawPeriod === 'past' ? 'past' : 'current'
    const validPeriod = rawPeriod === 'current' || rawPeriod === 'past'
    const validPage =
        typeof rawPage === 'string' && /^[1-9]\d*$/.test(rawPage) && Number(rawPage) <= maxPage

    if (validPeriod) {
        query.set('period', rawPeriod)
    }

    if (validPage && rawPeriod !== 'cancelled') {
        query.set('page', rawPage)
    }

    const needsRedirect =
        (search.period !== undefined && !validPeriod) ||
        (search.page !== undefined && !validPage) ||
        Object.keys(search).some((key) => key !== 'period' && key !== 'page')

    return {
        period,
        page: Number(query.get('page') ?? 1),
        href: localizedPath(
            `${navigation.cabinet.href}${query.size > 0 ? `?${query}` : ''}`,
            locale,
        ),
        needsRedirect,
    }
}

export function cabinetListHref(locale: Locale, period: CabinetPeriod, page = 1) {
    const query = new URLSearchParams({ period })

    if (page > 1) {
        query.set('page', String(page))
    }

    return localizedPath(`${navigation.cabinet.href}?${query}`, locale)
}

export function cabinetPagination({
    page,
    pageSize,
    totalItems,
}: MyRegistrationsResponse['pagination']) {
    const totalPages = Math.ceil(totalItems / pageSize)

    return {
        totalPages,
        previousPage: page > 1 ? page - 1 : null,
        nextPage: page < totalPages && page < maxPage ? page + 1 : null,
    }
}
