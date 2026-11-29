import type { RegistrationErrorInterpretation } from '@/[locale]/(public)/events/[id]/registration/_components/registration-errors'

import { describe, expect, it } from 'vitest'

import { getMessages } from '#/i18n/messages'
import { interpretRegistrationError } from '@/[locale]/(public)/events/[id]/registration/_components/registration-errors'

const participants = [{ email: '  "Team@Office"@Example.ORG  ' }, { email: 'free@example.org' }]

async function interpret(
    status: number,
    code: string,
    details: Record<string, unknown> = {},
    headers?: HeadersInit,
    locale: 'en' | 'ru' = 'en',
) {
    return interpretRegistrationError(
        Response.json({ error: { code, details } }, { status, headers }),
        getMessages('en').registration,
        participants,
        locale,
    )
}

function expectDefinitive(
    result: RegistrationErrorInterpretation,
): asserts result is RegistrationErrorInterpretation & { disposition: 'definitive' } {
    expect(result.disposition).toBe('definitive')
}

describe('registration server error interpretation', () => {
    it.each([
        [409, 'participant_owner_mismatch'],
        [428, 'participant_owner_precondition_required'],
    ] as const)(
        'recognizes owner precondition %s/%s as a stop, not a retry',
        async (status, code) => {
            const result = await interpret(status, code)

            expect(result).toMatchObject({
                code,
                disposition: 'definitive',
                fieldEmailIndexes: [],
                message: getMessages('en').registration.ownerChanged,
            })
            const unexpectedStatus = await interpret(503, code)
            expect(unexpectedStatus.disposition).toBe('unknown')
        },
    )

    it('maps duplicate participants separately from already registered emails', async () => {
        const duplicate = await interpret(422, 'duplicate_participant', {
            emails: ['"team@office"@example.org'],
        })
        const occupied = await interpret(409, 'already_registered', {
            emails: ['"team@office"@example.org'],
        })

        expectDefinitive(duplicate)
        expectDefinitive(occupied)
        expect(duplicate.code).toBe('duplicate_participant')
        expect(duplicate.fieldEmailIndexes).toStrictEqual([0])
        expect(duplicate.message).toContain('more than once')
        expect(occupied.code).toBe('already_registered')
        expect(occupied.fieldEmailIndexes).toStrictEqual([0])
        expect(occupied.message).toContain('already have seats')
        expect(occupied.fieldMessage).toContain('already has a seat')
    })

    it('keeps event capacity distinct from representative remaining seats', async () => {
        const seats = await interpret(409, 'no_seats', { available: 2 })
        const representative = await interpret(409, 'representative_limit_exceeded', {
            limit: 5,
            remaining: 1,
        })

        expectDefinitive(seats)
        expectDefinitive(representative)
        expect(seats.message).toContain('2 seats remain')
        expect(seats.message).toContain('whole registration')
        expect(representative.message).toContain('Only 1 more seat')
        expect(representative.message).not.toContain('seats remain')
    })

    it.each([
        ['registration_not_open', 409],
        ['registration_closed', 409],
        ['capacity_conflict', 409],
        ['event_not_found', 404],
    ] as const)('keeps %s as its own definitive state', async (code, status) => {
        const result = await interpret(
            status,
            code,
            code === 'registration_not_open'
                ? { registration_opens_at: '2030-01-01T10:00:00+03:00' }
                : {},
        )

        expectDefinitive(result)
        expect(result.code).toBe(code)
        expect(result.message).not.toContain('PRIVATE')
    })

    it('prefers a safe Retry-After header over details and falls back to details', async () => {
        const header = await interpret(
            429,
            'rate_limited',
            { retry_after: 9 },
            { 'Retry-After': '3' },
        )
        const fallback = await interpret(429, 'rate_limited', { retry_after: 9 })
        const unsafe = await interpret(
            429,
            'rate_limited',
            { retry_after: 9 },
            { 'Retry-After': 'private' },
        )

        expect(header).toMatchObject({
            code: 'rate_limited',
            disposition: 'rate-limited',
            retryAfter: 3,
        })
        expect(fallback).toMatchObject({ retryAfter: 9 })
        expect(unsafe).toMatchObject({ retryAfter: 9 })
    })

    it('uses the active locale and preserves the supplied offset in opening times', async () => {
        const english = await interpret(
            409,
            'registration_not_open',
            { registration_opens_at: '2030-01-01T10:00:00+03:00' },
            undefined,
            'en',
        )
        const russian = await interpret(
            409,
            'registration_not_open',
            { registration_opens_at: '2030-01-01T10:00:00+03:00' },
            undefined,
            'ru',
        )

        expect(english.message).toContain('Jan 1, 2030')
        expect(english.message).toContain('UTC+03:00')
        expect(russian.message).toContain('1 янв. 2030')
        expect(russian.message).toContain('UTC+03:00')
    })

    it('accepts only the bounded backend request ID shape', async () => {
        const safe = await interpretRegistrationError(
            Response.json(
                {
                    error: {
                        code: 'private_code',
                        requestId: 'EH-REQ-0123456789abcdef01234567',
                    },
                },
                { status: 409 },
            ),
            getMessages('en').registration,
            participants,
        )
        const unsafe = await interpretRegistrationError(
            Response.json(
                {
                    error: {
                        code: 'private_code',
                        requestId: 'Bearer secret-token',
                    },
                },
                { status: 409 },
            ),
            getMessages('en').registration,
            participants,
        )

        expect(safe.requestId).toBe('EH-REQ-0123456789abcdef01234567')
        expect(unsafe.requestId).toBeUndefined()
    })

    it('does not trust arbitrary codes, statuses or upstream messages', async () => {
        const unknownCode = await interpret(409, 'private_code', {}, undefined)
        const wrongStatus = await interpret(409, 'duplicate_participant', {}, undefined)
        const invalidBody = await interpretRegistrationError(
            Response.json({ error: { code: 'no_seats', message: 'PRIVATE' } }, { status: 409 }),
            getMessages('ru').registration,
            participants,
        )

        expect(unknownCode).toMatchObject({ code: null, disposition: 'unknown' })
        expect(wrongStatus).toMatchObject({ code: null, disposition: 'unknown' })
        expect(invalidBody).toMatchObject({
            code: 'no_seats',
            disposition: 'definitive',
        })
        expect(invalidBody.message).not.toContain('PRIVATE')
    })
})
