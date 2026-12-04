import { expect, it } from 'vitest'

import { managementPage, participantHref, selectedStatus } from './participant-query'

it('сохраняет канонический набор и отличает ошибку от фильтра по умолчанию', () => {
    expect(selectedStatus(undefined)).toBe('confirmed')
    expect(selectedStatus('all')).toBe('all')
    expect(selectedStatus('cancelled,pending_payment,confirmed,cancelled')).toBe(
        'confirmed,pending_payment,cancelled',
    )

    for (const invalid of ['', 'confirmed,', 'all,expired', ['confirmed'], 'other']) {
        expect(selectedStatus(invalid)).toBeNull()
    }

    expect(participantHref('admin', 'en', '42', 1, 'confirmed')).toBe(
        '/en/admin/events/42/participants',
    )
    expect(participantHref('admin', 'en', '42', 2, 'expired')).toBe(
        '/en/admin/events/42/participants?status=expired&page=2',
    )
})

it('проверяет обе границы номера страницы до запроса', () => {
    for (const invalid of ['', '0', '01', '1e2', '2147483648', ['2']]) {
        expect(managementPage(invalid)).toBe(1)
    }

    expect(managementPage('2147483647')).toBe(2_147_483_647)
})
