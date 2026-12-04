import type { MyRegistrationItem } from '@repo/api'

import { describe, expect, it } from 'vitest'

import { cabinetEventsSchema } from '#/modules/cabinet/list'

function seat(id: number, overrides: Partial<MyRegistrationItem> = {}): MyRegistrationItem {
    return {
        registrationId: `019b1000-0000-7000-8000-${String(id).padStart(12, '0')}`,
        groupId: `019b1000-0000-7000-8001-${String(id).padStart(12, '0')}`,
        eventId: 'event',
        isGroupAuthor: true,
        participant: { name: `Участник ${id}`, email: 'colleague@example.test' },
        event: {
            title: 'Событие',
            url: '/event',
            startsAt: '2030-01-02T00:00:00Z',
            endsAt: null,
            timezone: 'Europe/Moscow',
            published: true,
            lastReschedule: null,
        },
        status: 'confirmed',
        createdAt: `2026-01-${String(id).padStart(2, '0')}T00:00:00Z`,
        holdExpiresAt: null,
        amountMinor: 100,
        currency: 'RUB',
        cancellation: null,
        financial: null,
        payment: null,
        refund: null,
        actions: {
            cancel: {
                allowed: true,
                reason: null,
                cutoffAt: '2030-01-01T23:45:00Z',
                financialConsequence: null,
            },
            pay: null,
        },
        ...overrides,
    }
}

describe('Контракт серверной страницы кабинета', () => {
    it('сохраняет серверные карточки, полный состав группы и счётчики вне текущей страницы', () => {
        const card = seat(1)
        const member = seat(2, { groupId: card.groupId, status: 'cancelled' })
        const data = {
            items: [card],
            groups: { [card.groupId]: [member, card] },
            counts: { current: 24, past: 3, cancelled: 7 },
            pagination: { page: 2, pageSize: 20, totalItems: 24 },
            profile: { email: 'owner@example.test', name: null },
        }
        expect(cabinetEventsSchema.parse(data)).toStrictEqual(data)
    })

    it('не принимает прежний ответ со списком мест без серверных счётчиков и групп', () => {
        expect(
            cabinetEventsSchema.safeParse({
                items: [seat(1)],
                pagination: { page: 1, pageSize: 20, totalItems: 1 },
            }).success,
        ).toBe(false)
    })
})
