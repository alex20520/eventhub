import { afterEach, beforeEach, expect, it, vi } from 'vitest'

import { getMessages } from '#/i18n/messages'
import { participantOperationContextKey } from '#/modules/participant-session/operation-context'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { nextRouterMock } from '#/tests/mocks/next-navigation'
import { render, testSession } from '#/tests/participant-query-harness'
import { RegistrationForm } from '@/[locale]/(public)/events/[id]/registration/_components/registration-form'

vi.mock('@/[locale]/(public)/events/[id]/_components/use-own-event-booking', () => ({
    useOwnEventBooking: () => ({ ownBooking: { status: 'none' } }),
}))

const ownerUserId = 'participant-one'

function registrationForm(locale: 'en' | 'ru' = 'en') {
    const labels = getMessages(locale).registration

    return (
        <ParticipantSessionContext
            value={{
                ...testSession(ownerUserId),
                email: 'self@example.test',
            }}
        >
            <RegistrationForm
                eventId="event-42"
                labels={labels}
                initialMode="group"
                locale={locale}
            />
        </ParticipantSessionContext>
    )
}

function acceptedResponse(status: 200 | 201 = 201) {
    return Response.json(
        {
            groupId: 'group-42',
            eventId: 'event-42',
            amountMinor: 0,
            holdExpiresAt: null,
            seats: [
                {
                    registrationId: 'seat-42',
                    participantName: 'First',
                    status: 'confirmed',
                    amountMinor: 0,
                    currency: null,
                },
            ],
        },
        { status },
    )
}

async function fillTwoParticipants(
    screen: Awaited<ReturnType<typeof render>>,
    labels: ReturnType<typeof getMessages>['registration'],
) {
    await screen.getByRole('textbox', { name: labels.name, exact: true }).fill('First')
    await screen.getByRole('textbox', { name: labels.email, exact: true }).fill('first@example.org')
    await screen.getByRole('button', { name: labels.add }).click()
    await screen.getByRole('textbox', { name: labels.name, exact: true }).nth(1).fill('Second')
    await screen
        .getByRole('textbox', { name: labels.email, exact: true })
        .nth(1)
        .fill('second@example.org')
}

beforeEach(() => {
    sessionStorage.clear()
})

afterEach(() => {
    sessionStorage.clear()
    vi.restoreAllMocks()
})

it.each(['en', 'ru'] as const)(
    'maps duplicate_participant to rows and permits a corrected new operation in %s',
    async (locale) => {
        const labels = getMessages(locale).registration
        const request = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(
                Response.json(
                    {
                        error: {
                            code: 'duplicate_participant',
                            details: { emails: ['first@example.org'] },
                        },
                    },
                    { status: 422 },
                ),
            )
            .mockResolvedValueOnce(acceptedResponse())
        vi.stubGlobal('fetch', request)
        const screen = await render(registrationForm(locale))

        await fillTwoParticipants(screen, labels)
        await screen.getByRole('button', { name: labels.submit }).click()
        await expect
            .element(screen.getByText(labels.duplicateParticipant, { exact: true }))
            .toBeVisible()
        await expect
            .element(screen.getByRole('textbox', { name: labels.email, exact: true }).first())
            .toHaveAccessibleDescription(labels.emailDuplicate)
        await expect
            .element(screen.getByRole('textbox', { name: labels.email, exact: true }).nth(1))
            .toHaveValue('second@example.org')

        await screen
            .getByRole('textbox', { name: labels.email, exact: true })
            .first()
            .fill('corrected@example.org')
        await screen.getByRole('button', { name: labels.submit }).click()
        await expect
            .poll(() => nextRouterMock.replace)
            .toHaveBeenCalledWith(`/${locale}/cabinet/event-registrations/group-42`)
        expect(request).toHaveBeenCalledTimes(2)
        expect(request.mock.calls[0]?.[1]?.headers).not.toStrictEqual(
            request.mock.calls[1]?.[1]?.headers,
        )
    },
)

it('rejects the whole group for no_seats and distinguishes representative remaining seats', async () => {
    const labels = getMessages('en').registration
    const request = vi
        .fn<typeof fetch>()
        .mockResolvedValueOnce(
            Response.json(
                { error: { code: 'no_seats', details: { available: 2 } } },
                { status: 409 },
            ),
        )
        .mockResolvedValueOnce(
            Response.json(
                {
                    error: {
                        code: 'representative_limit_exceeded',
                        details: { available: 20, limit: 5, remaining: 1 },
                    },
                },
                { status: 409 },
            ),
        )
    vi.stubGlobal('fetch', request)
    const screen = await render(registrationForm())

    await fillTwoParticipants(screen, labels)
    await screen.getByRole('button', { name: labels.submit }).click()
    await expect.element(screen.getByText('2 seats remain', { exact: false })).toBeVisible()
    await expect
        .element(screen.getByRole('textbox', { name: labels.name, exact: true }).first())
        .toHaveValue('First')
    await expect
        .element(screen.getByRole('textbox', { name: labels.name, exact: true }).nth(1))
        .toHaveValue('Second')

    await screen.getByRole('button', { name: labels.submit }).click()
    await expect.element(screen.getByText('Only 1 more seat', { exact: false })).toBeVisible()
    await expect.element(screen.getByText('limit: 5', { exact: false })).toBeVisible()
    await expect
        .element(screen.getByText('2 seats remain', { exact: false }))
        .not.toBeInTheDocument()
    expect(request).toHaveBeenCalledTimes(2)
})

it('keeps an unknown outcome immutable and retries with the original body and key', async () => {
    const labels = getMessages('en').registration
    const request = vi
        .fn<typeof fetch>()
        .mockResolvedValueOnce(new Response('private upstream response', { status: 503 }))
        .mockResolvedValueOnce(acceptedResponse())
    vi.stubGlobal('fetch', request)
    const screen = await render(registrationForm())

    await screen.getByRole('textbox', { name: labels.name, exact: true }).fill('First')
    await screen.getByRole('textbox', { name: labels.email, exact: true }).fill('first@example.org')
    await screen.getByRole('button', { name: labels.submit }).click()
    await expect
        .element(screen.getByText(labels.submissionUnavailable, { exact: true }))
        .toBeVisible()
    await expect
        .element(screen.getByText('private upstream', { exact: false }))
        .not.toBeInTheDocument()
    const firstRequest = request.mock.calls[0]
    const retry = screen.getByRole('button', { name: labels.retrySubmission })
    await retry.click()
    await expect.element(screen.getByText('group-42', { exact: true })).toBeVisible()
    const secondRequest = request.mock.calls[1]
    expect(firstRequest?.[1]?.body).toBe(secondRequest?.[1]?.body)
    expect(firstRequest?.[1]?.headers).toStrictEqual(secondRequest?.[1]?.headers)
    expect(JSON.parse(sessionStorage.getItem(participantOperationContextKey)!)).toMatchObject({
        status: 'accepted',
        groupId: 'group-42',
    })
})

it('does not rotate a key automatically after idempotency_key_conflict', async () => {
    const labels = getMessages('en').registration
    const request = vi
        .fn<typeof fetch>()
        .mockResolvedValue(
            Response.json(
                { error: { code: 'idempotency_key_conflict', details: {} } },
                { status: 409 },
            ),
        )
    vi.stubGlobal('fetch', request)
    const screen = await render(registrationForm())

    await screen.getByRole('textbox', { name: labels.name, exact: true }).fill('First')
    await screen.getByRole('textbox', { name: labels.email, exact: true }).fill('first@example.org')
    await screen.getByRole('button', { name: labels.submit }).click()
    await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.idempotencyConflict)
    expect(request).toHaveBeenCalledTimes(1)
    const saved = JSON.parse(sessionStorage.getItem(participantOperationContextKey)!) as Record<
        string,
        unknown
    >
    expect(saved).toMatchObject({
        status: 'conflict',
        body: {
            eventId: 'event-42',
            participants: [{ name: 'First', email: 'first@example.org' }],
        },
    })

    if (typeof saved !== 'object' || saved === null || !('key' in saved)) {
        throw new TypeError('Expected a persisted operation key')
    }

    expect(saved.key).toBeTypeOf('string')
    await screen.getByRole('button', { name: labels.startNewRegistration }).click()
    expect(sessionStorage.getItem(participantOperationContextKey)).toBeNull()
})

it('uses Retry-After precedence and does not auto-retry during the cooldown', async () => {
    const labels = getMessages('en').registration
    const request = vi
        .fn<typeof fetch>()
        .mockResolvedValue(
            Response.json(
                { error: { code: 'rate_limited', details: { retry_after: 9 } } },
                { status: 429, headers: { 'Retry-After': '2' } },
            ),
        )
    vi.stubGlobal('fetch', request)
    const screen = await render(registrationForm())

    await screen.getByRole('textbox', { name: labels.name, exact: true }).fill('First')
    await screen.getByRole('textbox', { name: labels.email, exact: true }).fill('first@example.org')
    await screen.getByRole('button', { name: labels.submit }).click()

    await expect
        .element(screen.getByText(labels.retryAfter.replace('{seconds}', '2'), { exact: true }))
        .toBeVisible()
    await expect
        .element(screen.getByRole('button', { name: labels.retrySubmission }))
        .toBeDisabled()
    await new Promise<void>((resolve) => {
        globalThis.setTimeout(resolve, 100)
    })
    expect(request).toHaveBeenCalledTimes(1)
})

it('keeps normalized already-registered errors on stable rows through unrelated edits', async () => {
    const labels = getMessages('en').registration
    const request = vi.fn<typeof fetch>().mockResolvedValue(
        Response.json(
            {
                error: {
                    code: 'already_registered',
                    details: { emails: ['person@example.org'] },
                },
            },
            { status: 409 },
        ),
    )
    vi.stubGlobal('fetch', request)
    const screen = await render(registrationForm())

    const names = screen.getByRole('textbox', { name: labels.name, exact: true })
    const emails = screen.getByRole('textbox', { name: labels.email, exact: true })
    await names.nth(0).fill('Unrelated')
    await emails.nth(0).fill('unrelated@example.org')
    await screen.getByRole('button', { name: labels.add }).click()
    await names.nth(1).fill('Another')
    await emails.nth(1).fill('another@example.org')
    await screen.getByRole('button', { name: labels.add }).click()
    await names.nth(2).fill('Occupied')
    await emails.nth(2).fill(' Person@EXAMPLE.org ')
    await screen.getByRole('button', { name: labels.submit }).click()

    await expect.element(emails.nth(2)).toHaveAccessibleDescription(labels.alreadyRegisteredField)
    await screen.getByRole('button', { name: labels.remove.replace('{number}', '2') }).click()
    await names.nth(0).fill('Another edited name')
    await expect.element(emails.nth(1)).toHaveValue(' Person@EXAMPLE.org ')
    await expect.element(emails.nth(1)).toHaveAccessibleDescription(labels.alreadyRegisteredField)
    await emails.nth(1).fill('corrected@example.org')
    await expect.element(emails.nth(1)).toHaveAttribute('aria-invalid', 'false')
    await expect.element(emails.nth(0)).toHaveValue('unrelated@example.org')
})

it('blocks a POST when local duplicate validation is active', async () => {
    const labels = getMessages('en').registration
    const request = vi.fn<typeof fetch>()
    vi.stubGlobal('fetch', request)
    const screen = await render(registrationForm())

    const emails = screen.getByRole('textbox', { name: labels.email, exact: true })
    await emails.nth(0).fill('Person@example.org')
    await screen.getByRole('button', { name: labels.add }).click()
    await emails.nth(1).fill(' person@EXAMPLE.org ')
    await expect.element(emails.nth(0)).toHaveAccessibleDescription(labels.emailDuplicate)
    await screen.getByRole('button', { name: labels.submit }).click()

    expect(request).not.toHaveBeenCalled()
    await expect.element(emails.nth(1)).toHaveAccessibleDescription(labels.emailDuplicate)
})

it.each(['en', 'ru'] as const)(
    'keeps entered values and distinguishes registration refusal states in %s',
    async (locale) => {
        const labels = getMessages(locale).registration
        const request = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(
                Response.json(
                    { error: { code: 'invalid_registration_request', details: {} } },
                    { status: 422 },
                ),
            )
            .mockResolvedValueOnce(
                Response.json(
                    {
                        error: {
                            code: 'registration_not_open',
                            details: { registration_opens_at: '2030-01-01T10:00:00+03:00' },
                        },
                    },
                    { status: 409 },
                ),
            )
            .mockResolvedValueOnce(
                Response.json({ error: { code: 'registration_closed' } }, { status: 409 }),
            )
            .mockResolvedValueOnce(
                Response.json({ error: { code: 'capacity_conflict' } }, { status: 409 }),
            )
            .mockResolvedValueOnce(
                Response.json({ error: { code: 'event_not_found' } }, { status: 404 }),
            )
        vi.stubGlobal('fetch', request)
        const screen = await render(registrationForm(locale))
        const name = screen.getByRole('textbox', { name: labels.name, exact: true })
        const email = screen.getByRole('textbox', { name: labels.email, exact: true })
        await name.fill('Kept name')
        await email.fill('kept@example.org')

        await screen.getByRole('button', { name: labels.submit }).click()
        await expect.element(screen.getByText(labels.invalidRequest, { exact: true })).toBeVisible()
        await screen.getByRole('button', { name: labels.submit }).click()
        await expect
            .element(
                screen.getByText(
                    locale === 'en' ? /Registration is not open yet/ : /Запись ещё не открыта/,
                ),
            )
            .toBeVisible()
        await screen.getByRole('button', { name: labels.submit }).click()
        await expect
            .element(screen.getByText(labels.registrationClosed, { exact: true }))
            .toBeVisible()
        await screen.getByRole('button', { name: labels.submit }).click()
        await expect
            .element(screen.getByText(labels.capacityConflict, { exact: true }))
            .toBeVisible()
        await screen.getByRole('button', { name: labels.submit }).click()
        await expect.element(screen.getByText(labels.eventNotFound, { exact: true })).toBeVisible()
        await expect.element(name).toHaveValue('Kept name')
        await expect.element(email).toHaveValue('kept@example.org')
    },
)

it('uses details retry_after in the live cooldown and retries the original operation manually', async () => {
    const labels = getMessages('en').registration
    const request = vi
        .fn<typeof fetch>()
        .mockResolvedValueOnce(
            Response.json(
                {
                    error: {
                        code: 'rate_limited',
                        details: { retry_after: 1 },
                    },
                },
                { status: 429 },
            ),
        )
        .mockResolvedValueOnce(acceptedResponse())
    vi.stubGlobal('fetch', request)
    const screen = await render(registrationForm())

    await new Promise<void>((resolve) => {
        globalThis.setTimeout(resolve, 1200)
    })
    const name = screen.getByRole('textbox', { name: labels.name, exact: true })
    const email = screen.getByRole('textbox', { name: labels.email, exact: true })
    await name.fill('First')
    await email.fill('first@example.org')
    await screen.getByRole('button', { name: labels.submit }).click()
    await expect
        .element(screen.getByText(labels.retryAfter.replace('{seconds}', '1'), { exact: true }))
        .toBeVisible()
    expect(request).toHaveBeenCalledTimes(1)
    await new Promise<void>((resolve) => {
        globalThis.setTimeout(resolve, 1200)
    })
    await expect.element(screen.getByRole('button', { name: labels.retrySubmission })).toBeEnabled()
    await screen.getByRole('button', { name: labels.retrySubmission }).click()
    await expect.element(screen.getByText('group-42', { exact: true })).toBeVisible()
    const submissions = request.mock.calls.filter(([, options]) => options?.method === 'POST')
    expect(submissions).toHaveLength(2)
    expect(submissions[0]?.[1]?.body).toBe(submissions[1]?.[1]?.body)
    expect(submissions[0]?.[1]?.headers).toStrictEqual(submissions[1]?.[1]?.headers)
})

it('renders a validated request reference without exposing arbitrary upstream text', async () => {
    const labels = getMessages('en').registration
    const request = vi.fn<typeof fetch>().mockResolvedValue(
        Response.json(
            {
                error: {
                    code: 'unknown_private_code',
                    message: 'Bearer secret-token',
                    requestId: 'EH-REQ-0123456789abcdef01234567',
                },
            },
            { status: 409 },
        ),
    )
    vi.stubGlobal('fetch', request)
    const screen = await render(registrationForm())
    await screen.getByRole('textbox', { name: labels.name, exact: true }).fill('First')
    await screen.getByRole('textbox', { name: labels.email, exact: true }).fill('first@example.org')
    await screen.getByRole('button', { name: labels.submit }).click()

    await expect
        .element(screen.getByText('EH-REQ-0123456789abcdef01234567', { exact: true }))
        .toBeVisible()
    await expect
        .element(screen.getByText('Bearer secret-token', { exact: false }))
        .not.toBeInTheDocument()
})
