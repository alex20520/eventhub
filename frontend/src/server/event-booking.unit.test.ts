import { expect, it, vi } from 'vitest'

import { getParticipantCabinet } from '#/server/cabinet-adapter'
import { readPersonalBooking } from '#/server/event-booking'

vi.mock('server-only', () => ({}))
vi.mock('#/server/cabinet-adapter', async (importOriginal) => ({
    ...(await importOriginal<typeof import('#/server/cabinet-adapter')>()),
    getParticipantCabinet: vi.fn(),
}))

const owner = '019b1000-0000-7000-8000-000000000001'
const registration = {
    registrationId: '019b1000-0000-7000-8000-000000000003',
    groupId: '019b1000-0000-7000-8000-000000000004',
    status: 'pending_payment',
    holdExpiresAt: '2030-01-01T12:01:00Z',
} as const

function cabinet(date?: string) {
    const getOwnActiveEventRegistration = vi.fn(async () => ({
        data: { registration },
        error: undefined,
        response: new Response(null, { headers: date !== undefined ? { date } : {} }),
    }))
    vi.mocked(getParticipantCabinet, { partial: true }).mockResolvedValue({
        ownerUserId: owner,
        getOwnActiveEventRegistration,
    })
    return getOwnActiveEventRegistration
}

it('вычисляет остаток брони по времени ответа API', async () => {
    cabinet('Tue, 01 Jan 2030 12:00:00 GMT')
    await expect(readPersonalBooking('event', owner)).resolves.toStrictEqual({
        status: 'ready',
        owner,
        registration,
        remainingMs: 60_000,
    })
})

it('сбой времени сервера оставляет личное состояние неизвестным', async () => {
    cabinet()
    await expect(readPersonalBooking('event', owner)).resolves.toMatchObject({
        status: 'failed',
        registration: null,
    })
})

it('обнаруживает вход в другой вкладке до чтения личного места', async () => {
    const read = cabinet()
    await expect(readPersonalBooking('event', null)).resolves.toMatchObject({
        status: 'changed',
        registration: null,
    })
    expect(read).not.toHaveBeenCalled()
})
