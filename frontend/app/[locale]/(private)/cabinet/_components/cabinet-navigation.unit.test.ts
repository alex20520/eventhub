import { describe, expect, it } from 'vitest'

import {
    cabinetListHref,
    cabinetPagination,
    readCabinetNavigation,
} from '@/[locale]/(private)/cabinet/_components/cabinet-navigation'

describe('Навигация кабинета', () => {
    it('открывает текущий раздел и первую страницу без query', () => {
        expect(readCabinetNavigation('ru', {})).toStrictEqual({
            period: 'current',
            page: 1,
            href: '/ru/cabinet',
            needsRedirect: false,
        })
    })

    it.each(['1', '2', '2147483647'])(
        'сохраняет десятичную страницу %s в пределах int32 и локаль',
        (page) => {
            expect(readCabinetNavigation('en', { period: 'past', page })).toStrictEqual({
                period: 'past',
                page: Number(page),
                href: `/en/cabinet?period=past&page=${page}`,
                needsRedirect: false,
            })
        },
    )

    it.each([
        '',
        '0',
        '-1',
        '2147483648',
        '9007199254740993',
        '9'.repeat(400),
        '1.5',
        '1e2',
        '0x10',
        '+2',
        ' 2',
        '2 ',
        '01',
        'NaN',
        'Infinity',
        [],
        ['2'],
        ['2', '3'],
    ])('сбрасывает невалидную страницу %j, сохраняя past', (page) => {
        expect(readCabinetNavigation('ru', { period: 'past', page })).toStrictEqual({
            period: 'past',
            page: 1,
            href: '/ru/cabinet?period=past',
            needsRedirect: true,
        })
    })

    it.each(['', 'all', 'PAST', [], ['past'], ['past', 'current']])(
        'сбрасывает невалидный период %j, сохраняя страницу',
        (period) => {
            expect(readCabinetNavigation('en', { period, page: '2' })).toStrictEqual({
                period: 'current',
                page: 2,
                href: '/en/cabinet?page=2',
                needsRedirect: true,
            })
        },
    )

    it('удаляет посторонние параметры, сохраняя допустимую навигацию', () => {
        const normalized = readCabinetNavigation('ru', {
            period: 'past',
            page: '2',
            page_size: '100',
            locale: 'en',
            filter: ['cancelled', 'expired'],
        })
        expect(normalized.href).toBe('/ru/cabinet?period=past&page=2')
        expect(normalized.needsRedirect).toBe(true)
        expect(readCabinetNavigation('ru', { period: 'past', page: '2' }).needsRedirect).toBe(false)
    })

    it('сбрасывает оба невалидных параметра без повторного редиректа', () => {
        expect(readCabinetNavigation('en', { period: 'all', page: '' })).toStrictEqual({
            period: 'current',
            page: 1,
            href: '/en/cabinet',
            needsRedirect: true,
        })
        expect(readCabinetNavigation('en', {}).needsRedirect).toBe(false)
    })

    it('сбрасывает страницу при смене периода и восстанавливает прежний URL при возврате', () => {
        const original = readCabinetNavigation('en', { period: 'past', page: '3' })
        const other = new URL(cabinetListHref('en', 'current'), 'https://events.test')
        expect(readCabinetNavigation('en', Object.fromEntries(other.searchParams))).toMatchObject({
            period: 'current',
            page: 1,
            needsRedirect: false,
        })
        const back = new URL(original.href, 'https://events.test')
        expect(readCabinetNavigation('en', Object.fromEntries(back.searchParams))).toStrictEqual(
            original,
        )
        expect(cabinetListHref('en', 'past', 3)).toBe(original.href)
    })
})

describe('Серверная пагинация кабинета', () => {
    it.each([
        { page: 1, totalItems: 0, previousPage: null, nextPage: null, totalPages: 0 },
        { page: 1, totalItems: 20, previousPage: null, nextPage: null, totalPages: 1 },
        { page: 1, totalItems: 21, previousPage: null, nextPage: 2, totalPages: 2 },
        { page: 2, totalItems: 45, previousPage: 1, nextPage: 3, totalPages: 3 },
        { page: 3, totalItems: 45, previousPage: 2, nextPage: null, totalPages: 3 },
        { page: 9, totalItems: 21, previousPage: 8, nextPage: null, totalPages: 2 },
    ])('строит ссылки по серверному page=$page и totalItems=$totalItems', (testCase) => {
        const { nextPage, page, previousPage, totalItems, totalPages } = testCase
        expect(cabinetPagination({ page, pageSize: 20, totalItems })).toStrictEqual({
            previousPage,
            nextPage,
            totalPages,
        })
    })

    it('принимает pageSize из ответа, не вычисляет его по числу видимых строк', () => {
        expect(cabinetPagination({ page: 2, pageSize: 10, totalItems: 21 })).toStrictEqual({
            previousPage: 1,
            nextPage: 3,
            totalPages: 3,
        })
    })

    it('не строит ссылку за пределом int32', () => {
        expect(
            cabinetPagination({ page: 2_147_483_647, pageSize: 1, totalItems: 2_147_483_647 }),
        ).toStrictEqual({ previousPage: 2_147_483_646, nextPage: null, totalPages: 2_147_483_647 })
    })
})
