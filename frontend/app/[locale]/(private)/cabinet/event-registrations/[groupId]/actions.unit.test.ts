import { NextResponse } from 'next/server'
import { expect, it, vi } from 'vitest'

import { cancelRegistrationAction } from '#/modules/registration/cancellation/action'
import { cancelCabinetPlace } from '#/server/cabinet-handlers'
import { hasActionOrigin } from '#/server/participant-http'

vi.mock('#/server/participant-http', () => ({ hasActionOrigin: vi.fn() }))
vi.mock('#/server/cabinet-handlers', () => ({ cancelCabinetPlace: vi.fn() }))

it('отклоняет запрос с чужим Origin до вызова отмены', async () => {
    vi.mocked(hasActionOrigin).mockResolvedValue(false)
    await expect(cancelRegistrationAction('seat', 'key', 'owner')).resolves.toMatchObject({
        kind: 'rejected',
        status: 403,
        error: { code: 'invalid_origin' },
    })
    expect(cancelCabinetPlace).not.toHaveBeenCalled()
})

it('передаёт владельца и ключ повтора, сохраняет срок ограничения', async () => {
    vi.mocked(hasActionOrigin).mockResolvedValue(true)
    vi.mocked(cancelCabinetPlace).mockResolvedValue(
        NextResponse.json(
            { error: { code: 'rate_limited' } },
            {
                status: 429,
                headers: { 'Retry-After': '12' },
            },
        ),
    )
    await expect(cancelRegistrationAction('seat', 'same-key', 'owner')).resolves.toMatchObject({
        kind: 'limited',
        retryAfter: '12',
        status: 429,
    })
    expect(cancelCabinetPlace).toHaveBeenCalledWith('seat', 'same-key', 'owner')
})
