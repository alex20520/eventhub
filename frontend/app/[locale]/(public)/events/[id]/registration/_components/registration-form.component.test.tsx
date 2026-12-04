import type { Locale } from '#/i18n/messages'

import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { page, userEvent } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { participantOperationContextKey } from '#/modules/participant-session/operation-context'
import { ParticipantSessionBoundary } from '#/modules/participant-session/participant-session-boundary'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { nextRouterMock } from '#/tests/mocks/next-navigation'
import { render, testSession } from '#/tests/participant-query-harness'
import { RegistrationForm } from '@/[locale]/(public)/events/[id]/registration/_components/registration-form'

const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const recoveryKey = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'

vi.mock('@/[locale]/(public)/events/[id]/_components/use-own-event-booking', () => ({
    useOwnEventBooking: () => ({ ownBooking: { status: 'none' } }),
}))

beforeEach(() => {
    sessionStorage.clear()
})

afterEach(() => {
    sessionStorage.clear()
    vi.restoreAllMocks()
})

function registrationForm(
    labels: ReturnType<typeof getMessages>['registration'],
    currentOwner = ownerUserId,
    initialMode: 'group' | 'self' = 'group',
    locale: Locale = 'en',
) {
    return (
        <ParticipantSessionContext
            value={{
                ...testSession(currentOwner),
                email: 'self@example.test',
            }}
        >
            <RegistrationForm
                key={currentOwner}
                eventId="event-42"
                initialMode={initialMode}
                labels={labels}
                locale={locale}
            />
        </ParticipantSessionContext>
    )
}

function savePendingRecovery() {
    sessionStorage.setItem(
        participantOperationContextKey,
        JSON.stringify({
            version: 1,
            status: 'pending',
            ownerUserId,
            eventId: 'event-42',
            key: recoveryKey,
            body: {
                eventId: 'event-42',
                participants: [{ name: 'Original', email: 'original@example.com' }],
            },
        }),
    )
}

function requestUrl(input: Parameters<typeof fetch>[0]) {
    if (typeof input === 'string') {
        return input
    }

    if (input instanceof URL) {
        return input.href
    }
    return input.url
}

function acceptedResponse(groupId = 'group-accepted') {
    return Response.json(
        {
            groupId,
            eventId: 'event-42',
            amountMinor: 0,
            holdExpiresAt: null,
            seats: [
                {
                    registrationId: 'seat-accepted',
                    participantName: 'Original',
                    status: 'confirmed',
                    amountMinor: 0,
                    currency: null,
                },
            ],
        },
        { status: 201 },
    )
}

it.each<Locale>(['ru', 'en'])(
    'оформляет собственное место с подтверждённым email одной командой: %s',
    async (locale) => {
        const labels = getMessages(locale).registration
        const request = vi.fn<typeof fetch>().mockResolvedValue(acceptedResponse('own-group'))
        vi.stubGlobal('fetch', request)
        const screen = await render(registrationForm(labels, ownerUserId, 'self', locale))
        const email = screen.getByRole('textbox', { name: labels.email, exact: true })
        await expect.element(email).toHaveValue('self@example.test')
        await expect.element(email).toHaveAttribute('readonly')
        await screen.getByRole('textbox', { name: labels.name, exact: true }).fill('Своё имя')
        await screen.getByRole('button', { name: labels.submit }).click()
        await expect
            .poll(() => nextRouterMock.replace)
            .toHaveBeenCalledWith(`/${locale}/cabinet/event-registrations/own-group`)
        expect(request).toHaveBeenCalledTimes(1)
        expect(request.mock.calls[0]?.[0]).toBe('/api/participant/registrations')
        const options = request.mock.calls[0]?.[1]
        expect(options?.method).toBe('POST')
        expect(new Headers(options?.headers).get('x-participant-owner-id')).toBe(ownerUserId)
        expect(options?.body).toBe(
            JSON.stringify({
                eventId: 'event-42',
                registrationMode: 'self',
                participants: [{ name: 'Своё имя', email: 'self@example.test' }],
            }),
        )
    },
)

function deferredJsonResponse(status: number, payload: unknown) {
    let release = () => undefined
    const response = new Response(
        new ReadableStream<Uint8Array>({
            start(controller) {
                release = () => {
                    controller.enqueue(new TextEncoder().encode(JSON.stringify(payload)))
                    controller.close()
                }
            },
        }),
        {
            status,
            headers: { 'Content-Type': 'application/json' },
        },
    )

    return { release, response }
}

it.each<Locale>(['ru', 'en'])(
    'проверяет поля по контракту, сохраняет ошибочный ввод и принимает исправления на %s',
    async (locale) => {
        const labels = getMessages(locale).registration
        const request = vi.fn<typeof fetch>().mockResolvedValue(
            Response.json(
                {
                    groupId: 'group-free',
                    eventId: 'event-42',
                    amountMinor: 0,
                    holdExpiresAt: null,
                    seats: [
                        {
                            registrationId: 'seat-free',
                            participantName: 'Я'.repeat(200),
                            status: 'confirmed',
                            amountMinor: 0,
                            currency: null,
                        },
                    ],
                },
                { status: 201 },
            ),
        )
        vi.stubGlobal('fetch', request)
        const screen = await render(registrationForm(labels))
        const name = screen.getByRole('textbox', { name: labels.name, exact: true })
        const email = screen.getByRole('textbox', { name: labels.email, exact: true })
        const longName = 'Я'.repeat(201)
        const invalidEmail = '  team..office@example.org  '

        await name.fill(longName)
        await email.fill(invalidEmail)
        await userEvent.keyboard('{Tab}')
        await expect.element(name).toHaveAccessibleDescription(labels.nameInvalid)
        await expect.element(email).toHaveAccessibleDescription(labels.emailInvalid)
        await expect.element(name).toHaveAttribute('aria-invalid', 'true')
        await expect.element(email).toHaveAttribute('aria-invalid', 'true')
        await expect.element(name).toHaveValue(longName)
        await expect.element(email).toHaveValue(invalidEmail)

        const correctedName = 'Я'.repeat(200)
        const quotedEmail = '  "team@office"@example.org  '
        await name.fill(correctedName)
        await email.fill(quotedEmail)
        await userEvent.keyboard('{Tab}')
        await expect.element(name).toHaveAttribute('aria-invalid', 'false')
        await expect.element(email).toHaveAttribute('aria-invalid', 'false')
        await expect.element(name).toHaveValue(correctedName)
        await expect.element(email).toHaveValue(quotedEmail)
        await email.click()
        await userEvent.keyboard('{Enter}')
        await expect.poll(() => request.mock.calls.length).toBe(1)
        expect(request).toHaveBeenCalledWith(
            '/api/participant/registrations',
            expect.objectContaining({
                method: 'POST',
                // oxlint-disable-next-line typescript/no-unsafe-assignment
                headers: expect.objectContaining({ 'Idempotency-Key': expect.any(String) }),
            }),
        )
    },
)

it('saves the exact operation before POST and ignores a second submit while waiting', async () => {
    const labels = getMessages('en').registration
    let resolveRequest: ((response: Response) => void) | undefined
    const request = vi.fn<typeof fetch>().mockReturnValue(
        new Promise((resolve) => {
            resolveRequest = resolve
        }),
    )
    vi.stubGlobal('fetch', request)
    const screen = await render(registrationForm(labels))
    await screen.getByRole('textbox', { name: labels.name, exact: true }).fill('First')
    await screen.getByRole('textbox', { name: labels.email, exact: true }).fill('first@example.com')
    const submit = screen.getByRole('button', { name: labels.submit })

    await submit.click()
    await expect.poll(() => request.mock.calls.length).toBe(1)
    const saved = JSON.parse(sessionStorage.getItem(participantOperationContextKey)!)
    expect(saved).toMatchObject({
        version: 1,
        status: 'pending',
        ownerUserId,
        eventId: 'event-42',
        body: {
            eventId: 'event-42',
            participants: [{ name: 'First', email: 'first@example.com' }],
        },
    })
    await expect.element(screen.getByRole('button', { name: labels.submitting })).toBeDisabled()
    expect(request).toHaveBeenCalledTimes(1)

    resolveRequest?.(
        Response.json(
            {
                groupId: 'group-1',
                eventId: 'event-42',
                amountMinor: 0,
                holdExpiresAt: null,
                seats: [
                    {
                        registrationId: 'seat-1',
                        participantName: 'First',
                        status: 'confirmed',
                        amountMinor: 0,
                        currency: null,
                    },
                ],
            },
            { status: 201 },
        ),
    )
    await expect
        .poll(() => nextRouterMock.replace)
        .toHaveBeenCalledWith('/en/cabinet/event-registrations/group-1')
    expect(JSON.parse(sessionStorage.getItem(participantOperationContextKey)!)).toMatchObject({
        status: 'accepted',
        groupId: 'group-1',
    })
})

it('keeps a null protected retry guarded and disabled while pending', async () => {
    const labels = getMessages('en').registration
    savePendingRecovery()
    let resolveProtected: ((response: null) => void) | undefined
    const runProtected = vi.fn(
        async () =>
            new Promise<null>((resolve) => {
                resolveProtected = resolve
            }),
    )
    const request = vi.fn<typeof fetch>()
    vi.stubGlobal('fetch', request)
    const screen = await render(
        <ParticipantSessionContext value={{ ...testSession(ownerUserId), runAction: runProtected }}>
            <RegistrationForm eventId="event-42" labels={labels} />
        </ParticipantSessionContext>,
    )

    await screen.getByRole('button', { name: labels.recoverOperation }).click()
    const retry = screen.getByRole('button', { name: labels.retrySubmission })
    await retry.click()
    expect(runProtected).toHaveBeenCalledTimes(1)
    expect(request).not.toHaveBeenCalled()
    await expect.element(retry).toBeDisabled()

    resolveProtected?.(null)
    await expect.element(retry).toBeEnabled()
    expect(runProtected).toHaveBeenCalledTimes(1)
    expect(request).not.toHaveBeenCalled()
})

it('offers explicit recovery without posting, then replays the immutable body and key', async () => {
    const labels = getMessages('en').registration
    savePendingRecovery()
    const request = vi.fn<typeof fetch>().mockResolvedValue(
        Response.json(
            {
                groupId: 'group-recovered',
                eventId: 'event-42',
                amountMinor: 0,
                holdExpiresAt: null,
                seats: [
                    {
                        registrationId: 'seat-recovered',
                        participantName: 'Original',
                        status: 'confirmed',
                        amountMinor: 0,
                        currency: null,
                    },
                ],
            },
            { status: 201 },
        ),
    )
    vi.stubGlobal('fetch', request)
    const screen = await render(registrationForm(labels))

    await expect
        .element(screen.getByRole('button', { name: labels.recoverOperation }))
        .toBeVisible()
    expect(request).not.toHaveBeenCalled()
    await screen.getByRole('button', { name: labels.recoverOperation }).click()
    const name = screen.getByRole('textbox', { name: labels.name, exact: true })
    const email = screen.getByRole('textbox', { name: labels.email, exact: true })
    await expect.element(name).toHaveValue('Original')
    await expect.element(email).toHaveValue('original@example.com')
    await name.fill('Edited')
    await expect
        .element(screen.getByRole('button', { name: labels.retrySubmission }))
        .toBeDisabled()
    await screen.getByRole('button', { name: labels.recoveryRestore }).click()
    await screen.getByRole('button', { name: labels.retrySubmission }).click()

    await expect.element(screen.getByText('group-recovered', { exact: true })).toBeVisible()
    expect(request.mock.calls.filter(([, init]) => init?.method === 'POST')).toHaveLength(1)
    expect(request.mock.calls[0]?.[1]?.body).toBe(
        JSON.stringify({
            eventId: 'event-42',
            participants: [{ name: 'Original', email: 'original@example.com' }],
        }),
    )
    expect(new Headers(request.mock.calls[0]?.[1]?.headers).get('Idempotency-Key')).toBe(
        recoveryKey,
    )
    expect(new Headers(request.mock.calls[0]?.[1]?.headers).get('X-Participant-Owner-Id')).toBe(
        ownerUserId,
    )
})

it.each(['draft', 'unknown-outcome-recovery'] as const)(
    'stops $0 when the cookie changes after the preflight captured A, without creating or replaying under B',
    async (scenario) => {
        const messages = getMessages('en')
        const otherOwner = '019b1000-0000-7000-8000-000000000002'
        let cookieOwner = ownerUserId
        let sessionReads = 0
        let resolvePreflight: (response: Response) => void = () => undefined
        const capturedPreflight = new Promise<Response>((resolve) => {
            resolvePreflight = resolve
        })
        const submissions: RequestInit[] = []
        const request = vi.fn<typeof fetch>().mockImplementation(async (input, init) => {
            if (input === '/api/participant/session') {
                sessionReads += 1

                if (sessionReads === 2) {
                    return capturedPreflight
                }

                return Response.json({ user: { id: cookieOwner, email: 'session@example.test' } })
            }

            submissions.push(init!)
            // Simulate the BFF checking its captured POST cookie B against A.
            return Response.json({ error: { code: 'participant_owner_mismatch' } }, { status: 409 })
        })
        vi.stubGlobal('fetch', request)

        if (scenario === 'unknown-outcome-recovery') {
            savePendingRecovery()
        }

        const storageWrites = vi.spyOn(Storage.prototype, 'setItem')

        const screen = await render(
            <ParticipantSessionBoundary
                labels={messages.auth}
                returnPath="/en/events/event-42/registration"
            >
                <RegistrationForm
                    eventId="event-42"
                    initialMode="group"
                    labels={messages.registration}
                />
            </ParticipantSessionBoundary>,
        )
        const labels = messages.registration

        if (scenario === 'unknown-outcome-recovery') {
            await screen.getByRole('button', { name: labels.recoverOperation }).click()
            await screen.getByRole('button', { name: labels.retrySubmission }).click()
        } else {
            await screen.getByRole('textbox', { name: labels.name, exact: true }).fill('Original')
            await screen
                .getByRole('textbox', { name: labels.email, exact: true })
                .fill('original@example.com')
            await screen.getByRole('button', { name: labels.submit }).click()
        }

        await expect.poll(() => sessionReads).toBe(2)
        const saved = JSON.parse(sessionStorage.getItem(participantOperationContextKey)!) as {
            body: unknown
            key: string
        }
        cookieOwner = otherOwner
        resolvePreflight(
            Response.json({ user: { id: ownerUserId, email: 'session@example.test' } }),
        )

        await expect
            .element(screen.getByRole('textbox', { name: labels.name, exact: true }))
            .toHaveValue('')
        await expect
            .element(screen.getByRole('textbox', { name: labels.email, exact: true }))
            .toHaveValue('')
        expect(submissions).toHaveLength(1)
        expect(cookieOwner).toBe(otherOwner)
        expect(request.mock.calls.every(([, init]) => init?.method !== 'DELETE')).toBe(true)
        expect(new Headers(submissions[0]?.headers).get('X-Participant-Owner-Id')).toBe(ownerUserId)
        expect(submissions[0]?.body).toBe(JSON.stringify(saved.body))
        expect(new Headers(submissions[0]?.headers).get('Idempotency-Key')).toBe(saved.key)
        const operationWrites = storageWrites.mock.calls.filter(
            ([key]) => key === participantOperationContextKey,
        )
        expect(operationWrites).toHaveLength(scenario === 'draft' ? 1 : 0)

        for (const [, value] of operationWrites) {
            expect(JSON.parse(value)).toMatchObject({ key: saved.key, ownerUserId })
        }

        expect(sessionStorage.getItem(participantOperationContextKey)).toBeNull()
        await expect
            .element(screen.getByText('original@example.com', { exact: false }))
            .not.toBeInTheDocument()
        expect(sessionReads).toBe(3)
    },
)

it.each([
    [409, 'participant_owner_mismatch'],
    [428, 'participant_owner_precondition_required'],
] as const)(
    'blocks and clears a standalone form on %s/%s, without offering a new key',
    async (status, code) => {
        const labels = getMessages('en').registration
        savePendingRecovery()
        const request = vi
            .fn<typeof fetch>()
            .mockResolvedValue(Response.json({ error: { code } }, { status }))
        vi.stubGlobal('fetch', request)
        const screen = await render(registrationForm(labels))
        await screen.getByRole('button', { name: labels.recoverOperation }).click()
        await screen.getByRole('button', { name: labels.retrySubmission }).click()

        await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.ownerChanged)
        expect(sessionStorage.getItem(participantOperationContextKey)).toBeNull()
        expect(request).toHaveBeenCalledTimes(1)
        await expect
            .element(screen.getByRole('form', { name: labels.title }))
            .not.toBeInTheDocument()
        await expect
            .element(screen.getByRole('button', { name: labels.retrySubmission }))
            .not.toBeInTheDocument()
        await expect
            .element(screen.getByRole('button', { name: labels.startNewRegistration }))
            .not.toBeInTheDocument()
    },
)

it('returns recovered definitive refusals to an editable new operation', async () => {
    const labels = getMessages('en').registration
    savePendingRecovery()
    const request = vi
        .fn<typeof fetch>()
        .mockResolvedValueOnce(
            Response.json(
                {
                    error: {
                        code: 'already_registered',
                        details: { emails: ['original@example.com'] },
                    },
                },
                { status: 409 },
            ),
        )
        .mockResolvedValueOnce(acceptedResponse('group-new-operation'))
    vi.stubGlobal('fetch', request)
    const screen = await render(registrationForm(labels))

    await screen.getByRole('button', { name: labels.recoverOperation }).click()
    await screen.getByRole('button', { name: labels.retrySubmission }).click()
    await expect.element(screen.getByText(labels.alreadyRegistered, { exact: true })).toBeVisible()
    await screen
        .getByRole('textbox', { name: labels.email, exact: true })
        .fill('replacement@example.com')
    await screen.getByRole('button', { name: labels.submit }).click()
    await expect
        .poll(() => nextRouterMock.replace)
        .toHaveBeenCalledWith('/en/cabinet/event-registrations/group-new-operation')

    expect(request).toHaveBeenCalledTimes(2)
    expect(new Headers(request.mock.calls[0]?.[1]?.headers).get('Idempotency-Key')).toBe(
        recoveryKey,
    )
    expect(new Headers(request.mock.calls[1]?.[1]?.headers).get('Idempotency-Key')).not.toBe(
        recoveryKey,
    )
    expect(request.mock.calls[1]?.[1]?.body).toBe(
        JSON.stringify({
            eventId: 'event-42',
            registrationMode: 'group',
            participants: [{ name: 'Original', email: 'replacement@example.com' }],
        }),
    )
})

it('warns honestly when accepted replacement and cleanup both fail', async () => {
    const labels = getMessages('en').registration
    savePendingRecovery()
    const request = vi.fn<typeof fetch>().mockResolvedValue(acceptedResponse('group-memory-only'))
    vi.stubGlobal('fetch', request)
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
        throw new Error('writes blocked')
    })
    vi.spyOn(Storage.prototype, 'removeItem').mockImplementation(() => {
        throw new Error('deletes blocked')
    })
    const screen = await render(registrationForm(labels))

    await screen.getByRole('button', { name: labels.recoverOperation }).click()
    await screen.getByRole('button', { name: labels.retrySubmission }).click()
    await expect.element(screen.getByText('group-memory-only', { exact: true })).toBeVisible()
    await expect
        .element(screen.getByText(labels.acceptedStorageUnavailable, { exact: true }))
        .toHaveTextContent(labels.acceptedStorageUnavailable)
    expect(sessionStorage.getItem(participantOperationContextKey)).toContain('Original')
})

it.each([
    {
        name: 'conflict',
        payload: { error: { code: 'idempotency_key_conflict', details: {} } },
        status: 409,
    },
    {
        name: 'rate limit',
        payload: { error: { code: 'rate_limited', details: { retry_after: 9 } } },
        status: 429,
    },
    {
        name: 'definitive refusal',
        payload: {
            error: {
                code: 'already_registered',
                details: { emails: ['first@example.com'] },
            },
        },
        status: 409,
    },
    {
        name: 'accepted response',
        payload: {
            groupId: 'group-late',
            eventId: 'event-42',
            amountMinor: 0,
            holdExpiresAt: null,
            seats: [
                {
                    registrationId: 'seat-late',
                    participantName: 'First',
                    status: 'confirmed',
                    amountMinor: 0,
                    currency: null,
                },
            ],
        },
        status: 201,
    },
] as const)(
    'ignores a late $name response after an owner switch remounts the form',
    async ({ payload, status }) => {
        const labels = getMessages('en').registration
        const deferred = deferredJsonResponse(status, payload)
        const request = vi.fn<typeof fetch>().mockResolvedValue(deferred.response)
        vi.stubGlobal('fetch', request)
        const screen = await render(registrationForm(labels))
        await screen.getByRole('textbox', { name: labels.name, exact: true }).fill('First')
        await screen
            .getByRole('textbox', { name: labels.email, exact: true })
            .fill('first@example.com')
        await screen.getByRole('button', { name: labels.submit }).click()
        await expect.poll(() => request.mock.calls.length).toBe(1)

        const replacement = {
            version: 1,
            status: 'accepted',
            ownerUserId: 'replacement-owner',
            eventId: 'event-42',
            key: 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
            groupId: 'replacement-group',
        }
        sessionStorage.setItem(participantOperationContextKey, JSON.stringify(replacement))
        await screen.rerender(registrationForm(labels, replacement.ownerUserId, 'self'))
        await expect.element(screen.getByText(replacement.groupId, { exact: true })).toBeVisible()
        deferred.release()
        await new Promise<void>((resolve) => {
            globalThis.setTimeout(resolve, 50)
        })

        expect(sessionStorage.getItem(participantOperationContextKey)).toBe(
            JSON.stringify(replacement),
        )
        await expect.element(screen.getByText(replacement.groupId, { exact: true })).toBeVisible()
        await expect
            .element(screen.getByText('group-late', { exact: true }))
            .not.toBeInTheDocument()
    },
)

it('does not post an accepted operation after remount and does not expose saved PII', async () => {
    sessionStorage.setItem(
        participantOperationContextKey,
        JSON.stringify({
            version: 1,
            status: 'accepted',
            ownerUserId,
            eventId: 'event-42',
            key: recoveryKey,
            groupId: 'group-known',
        }),
    )
    const request = vi.fn<typeof fetch>().mockResolvedValue(new Response(null, { status: 503 }))
    vi.stubGlobal('fetch', request)
    const screen = await render(
        registrationForm(getMessages('en').registration, ownerUserId, 'self'),
    )

    await expect.element(screen.getByText('group-known', { exact: true })).toBeVisible()
    await expect.element(screen.getByText('Original', { exact: true })).not.toBeInTheDocument()
    expect(request).toHaveBeenCalledExactlyOnceWith(
        '/api/participant/registration-groups/group-known/payment-status',
        expect.objectContaining({ method: 'GET', cache: 'no-store' }),
    )
})

it('warns before POST when sessionStorage is unavailable and requires explicit continuation', async () => {
    const labels = getMessages('en').registration
    const request = vi.fn<typeof fetch>().mockResolvedValue(
        Response.json(
            {
                groupId: 'group-1',
                eventId: 'event-42',
                amountMinor: 0,
                holdExpiresAt: null,
                seats: [
                    {
                        registrationId: 'seat-1',
                        participantName: 'First',
                        status: 'confirmed',
                        amountMinor: 0,
                        currency: null,
                    },
                ],
            },
            { status: 201 },
        ),
    )
    vi.stubGlobal('fetch', request)
    const setItem = vi.spyOn(Storage.prototype, 'setItem').mockImplementationOnce(() => {
        throw new Error('storage disabled')
    })
    const screen = await render(registrationForm(labels))
    await screen.getByRole('textbox', { name: labels.name, exact: true }).fill('First')
    await screen.getByRole('textbox', { name: labels.email, exact: true }).fill('first@example.com')
    await screen.getByRole('button', { name: labels.submit }).click()

    await expect.element(screen.getByText(labels.storageUnavailable, { exact: true })).toBeVisible()
    expect(request).not.toHaveBeenCalled()
    await screen.getByRole('button', { name: labels.continueWithoutRecovery }).click()
    await expect.poll(() => request.mock.calls.length).toBe(1)
    expect(setItem.mock.calls.length).toBeGreaterThanOrEqual(2)
})

it.each<Locale>(['ru', 'en'])(
    'показывает индивидуальную форму с одной обязательной строкой на %s',
    async (locale) => {
        const labels = getMessages(locale).registration
        const screen = await render(registrationForm(labels, ownerUserId, 'self'))

        await expect
            .element(screen.getByRole('radio', { name: labels.self, exact: true }))
            .toBeChecked()
        expect(
            screen
                .getByRole('group', { name: labels.participant.replace('{number}', '1') })
                .elements(),
        ).toHaveLength(1)
        await expect
            .element(screen.getByRole('textbox', { name: labels.name, exact: true }))
            .toBeRequired()
        await expect
            .element(screen.getByRole('textbox', { name: labels.email, exact: true }))
            .toBeRequired()
        await expect
            .element(screen.getByRole('textbox', { name: labels.email, exact: true }))
            .toHaveValue('self@example.test')
        await expect
            .element(screen.getByRole('textbox', { name: labels.email, exact: true }))
            .toHaveAttribute('readonly')
        await expect
            .element(screen.getByRole('button', { name: labels.remove.replace('{number}', '1') }))
            .not.toBeInTheDocument()
        await expect
            .element(screen.getByRole('button', { name: labels.add }))
            .not.toBeInTheDocument()
        expect(screen.getByRole('textbox').elements()).toHaveLength(2)
    },
)

it.each<Locale>(['ru', 'en'])(
    'позволяет записать коллег без собственного места и без запросов на %s',
    async (locale) => {
        const labels = getMessages(locale).registration
        const request = vi.fn<typeof fetch>()
        vi.stubGlobal('fetch', request)
        const screen = await render(registrationForm(labels))
        await screen.getByText(labels.group, { exact: true }).click()
        await expect.element(screen.getByText(labels.groupHint, { exact: true })).toBeVisible()

        for (let index = 0; index < 3; index += 1) {
            if (index > 0) {
                await screen.getByRole('button', { name: labels.add }).click()
            }

            await screen
                .getByRole('textbox', { name: labels.name, exact: true })
                .nth(index)
                .fill(`Colleague ${index + 1}`)
            await screen
                .getByRole('textbox', { name: labels.email, exact: true })
                .nth(index)
                .fill(`colleague${index + 1}@example.com`)
        }

        expect(
            screen.getByRole('textbox', { name: labels.name, exact: true }).elements(),
        ).toHaveLength(3)
        await expect
            .element(screen.getByRole('status').element().querySelector<HTMLElement>('.sr-only')!)
            .toHaveTextContent(labels.count.replace('{count}', '3'))
        // Editing fields does not submit without an explicit submit command.
        await userEvent.keyboard('{Tab}')
        expect(request).not.toHaveBeenCalled()
        expect(globalThis.location.href).not.toContain('colleague')
        await expect
            .element(screen.getByRole('textbox', { name: labels.email, exact: true }).nth(2))
            .toHaveValue('colleague3@example.com')
    },
)

it('добавляет вторую и пятую строки, блокирует шестую и сохраняет исходный ввод', async () => {
    const labels = getMessages('ru').registration
    const screen = await render(registrationForm(labels))
    const name = screen.getByRole('textbox', { name: labels.name, exact: true }).first()
    const email = screen.getByRole('textbox', { name: labels.email, exact: true }).first()
    await name.fill('Анна')
    await email.fill('anna@example.com')
    await screen.getByText(labels.group, { exact: true }).click()

    for (let count = 2; count <= 5; count += 1) {
        await screen.getByRole('button', { name: labels.add }).click()
        await expect
            .element(screen.getByRole('status').element().querySelector<HTMLElement>('.sr-only')!)
            .toHaveTextContent(labels.count.replace('{count}', String(count)))
        await expect
            .element(screen.getByRole('textbox', { name: labels.name, exact: true }).nth(count - 1))
            .toHaveFocus()
    }

    const add = screen.getByRole('button', { name: labels.add })
    await expect.element(add).toBeDisabled()
    // Native disabled activation also guards repeated/programmatic clicks.
    const addElement = add.element()

    if (!(addElement instanceof HTMLButtonElement)) {
        throw new TypeError('Expected an add button')
    }

    addElement.click()
    expect(screen.getByRole('textbox', { name: labels.name, exact: true }).elements()).toHaveLength(
        5,
    )
    await expect.element(name).toHaveValue('Анна')
    await expect.element(email).toHaveValue('anna@example.com')
    await expect.element(screen.getByText(labels.limit, { exact: true })).toBeVisible()
    await expect
        .element(screen.getByRole('radio', { name: labels.self, exact: true }))
        .toBeDisabled()
})

it('adds participants with click-only assistive activation and keyboard activation', async () => {
    const labels = getMessages('en').registration
    const screen = await render(registrationForm(labels))
    await screen.getByText(labels.group, { exact: true }).click()
    const add = screen.getByRole('button', { name: labels.add })
    const addElement = add.element()

    if (!(addElement instanceof HTMLButtonElement)) {
        throw new TypeError('Expected an add button')
    }

    addElement.click()
    await expect
        .element(screen.getByRole('status').element().querySelector<HTMLElement>('.sr-only')!)
        .toHaveTextContent(labels.count.replace('{count}', '2'))
    addElement.focus()
    await userEvent.keyboard('{Enter}')
    await expect
        .element(screen.getByRole('status').element().querySelector<HTMLElement>('.sr-only')!)
        .toHaveTextContent(labels.count.replace('{count}', '3'))
    addElement.focus()
    await userEvent.keyboard(' ')
    await expect
        .element(screen.getByRole('status').element().querySelector<HTMLElement>('.sr-only')!)
        .toHaveTextContent(labels.count.replace('{count}', '4'))
})

it('удаляет среднюю строку, сохраняет соседей и возвращает фокус в следующую строку', async () => {
    const labels = getMessages('en').registration
    const screen = await render(registrationForm(labels))
    await screen.getByText(labels.group, { exact: true }).click()

    for (let index = 0; index < 3; index += 1) {
        if (index > 0) {
            await screen.getByRole('button', { name: labels.add }).click()
        }

        await screen
            .getByRole('textbox', { name: labels.name, exact: true })
            .nth(index)
            .fill(`Name ${index}`)
        await screen
            .getByRole('textbox', { name: labels.email, exact: true })
            .nth(index)
            .fill(`email${index}@example.com`)
    }

    await screen.getByRole('button', { name: labels.remove.replace('{number}', '2') }).click()
    await expect
        .element(screen.getByRole('textbox', { name: labels.name, exact: true }).nth(0))
        .toHaveValue('Name 0')
    await expect
        .element(screen.getByRole('textbox', { name: labels.email, exact: true }).nth(0))
        .toHaveValue('email0@example.com')
    await expect
        .element(screen.getByRole('textbox', { name: labels.name, exact: true }).nth(1))
        .toHaveValue('Name 2')
    await expect
        .element(screen.getByRole('textbox', { name: labels.email, exact: true }).nth(1))
        .toHaveValue('email2@example.com')
    await expect
        .element(screen.getByRole('textbox', { name: labels.name, exact: true }).nth(1))
        .toHaveFocus()

    await screen.getByRole('button', { name: labels.remove.replace('{number}', '2') }).click()
    await expect
        .element(screen.getByRole('textbox', { name: labels.name, exact: true }))
        .toHaveFocus()
    const removeLast = screen.getByRole('button', { name: labels.remove.replace('{number}', '1') })
    await expect.element(removeLast).not.toBeInTheDocument()
    await expect
        .element(screen.getByRole('status').element().querySelector<HTMLElement>('.sr-only')!)
        .toHaveTextContent(labels.count.replace('{count}', '1'))
    await screen.getByText(labels.self, { exact: true }).click()
    await expect
        .element(screen.getByRole('textbox', { name: labels.name, exact: true }))
        .toHaveValue('Name 0')
})

it.each<Locale>(['ru', 'en'])(
    'сохраняет связанные name/email ошибки нужного участника после удаления и добавления на %s',
    async (locale) => {
        const labels = getMessages(locale).registration
        const screen = await render(registrationForm(labels))
        await screen.getByText(labels.group, { exact: true }).click()
        await screen.getByRole('textbox', { name: labels.name, exact: true }).fill('First')
        await screen
            .getByRole('textbox', { name: labels.email, exact: true })
            .fill('first@example.com')
        await screen.getByRole('button', { name: labels.add }).click()
        await screen.getByRole('textbox', { name: labels.name, exact: true }).nth(1).fill('Removed')
        await screen
            .getByRole('textbox', { name: labels.email, exact: true })
            .nth(1)
            .fill('removed@example.com')
        await screen.getByRole('button', { name: labels.add }).click()
        const secondName = screen.getByRole('textbox', { name: labels.name, exact: true }).nth(2)
        const secondEmail = screen.getByRole('textbox', { name: labels.email, exact: true }).nth(2)
        await secondName.fill('   ')
        await secondEmail.click()
        await screen.getByRole('button', { name: labels.add }).click()
        await expect.element(secondName).toHaveAccessibleDescription(labels.nameRequired)
        await expect.element(secondEmail).toHaveAccessibleDescription(labels.emailRequired)
        await screen.getByRole('textbox', { name: labels.name, exact: true }).nth(3).fill('Third')
        await screen
            .getByRole('textbox', { name: labels.email, exact: true })
            .nth(3)
            .fill('third@example.com')
        await screen.getByRole('button', { name: labels.remove.replace('{number}', '2') }).click()

        const remainingName = screen.getByRole('textbox', { name: labels.name, exact: true }).nth(1)
        const remainingEmail = screen
            .getByRole('textbox', { name: labels.email, exact: true })
            .nth(1)
        await expect.element(remainingName).toHaveValue('   ')
        await expect.element(remainingName).toHaveAccessibleDescription(labels.nameRequired)
        await expect.element(remainingEmail).toHaveAccessibleDescription(labels.emailRequired)
        await expect.element(remainingName).toHaveAttribute('aria-invalid', 'true')
        await expect.element(remainingName).toHaveFocus()
        await expect
            .element(screen.getByRole('textbox', { name: labels.name, exact: true }).nth(2))
            .toHaveAttribute('aria-invalid', 'false')
        await expect
            .element(screen.getByRole('textbox', { name: labels.email, exact: true }).nth(2))
            .toHaveValue('third@example.com')
        await screen.getByRole('button', { name: labels.add }).click()
        await expect.element(remainingEmail).toHaveAccessibleDescription(labels.emailRequired)
        await expect
            .element(screen.getByRole('textbox', { name: labels.name, exact: true }).nth(3))
            .toHaveValue('')
        await expect
            .element(screen.getByRole('textbox', { name: labels.name, exact: true }).nth(3))
            .toHaveAttribute('aria-invalid', 'false')

        await remainingName.fill('Corrected')
        await remainingEmail.fill('corrected@example.com')
        await expect.element(remainingName).toHaveAttribute('aria-invalid', 'false')
        await expect.element(remainingEmail).toHaveAttribute('aria-invalid', 'false')
    },
)

it.each<Locale>(['ru', 'en'])(
    'показывает повторы у всех строк, сохраняет остальные ошибки и очищает их после исправления или удаления на %s',
    async (locale) => {
        const labels = getMessages(locale).registration
        const screen = await render(registrationForm(labels))
        await screen.getByText(labels.group, { exact: true }).click()

        const names = screen.getByRole('textbox', { name: labels.name, exact: true })
        const emails = screen.getByRole('textbox', { name: labels.email, exact: true })
        await names.nth(0).fill('First')
        await emails.nth(0).fill('  "Team@Office"@Example.ORG  ')
        await screen.getByRole('button', { name: labels.add }).click()
        await names.nth(1).fill('Second')
        await emails.nth(1).fill('"team@office"@example.org')
        await screen.getByRole('button', { name: labels.add }).click()
        await names.nth(2).fill('Third')
        await emails.nth(2).fill('distinct@example.org')
        await screen.getByRole('button', { name: labels.add }).click()
        await names.nth(3).fill('Fourth')
        await emails.nth(3).fill(' "TEAM@OFFICE"@example.org ')

        await expect.element(emails.nth(0)).toHaveAccessibleDescription(labels.emailDuplicate)
        await expect.element(emails.nth(1)).toHaveAccessibleDescription(labels.emailDuplicate)
        await expect.element(emails.nth(3)).toHaveAccessibleDescription(labels.emailDuplicate)
        await expect.element(emails.nth(2)).toHaveAttribute('aria-invalid', 'false')
        await expect.element(names.nth(0)).toHaveValue('First')
        await expect.element(emails.nth(2)).toHaveValue('distinct@example.org')

        await emails.nth(1).fill('fixed@example.org')
        await expect.element(emails.nth(0)).toHaveAccessibleDescription(labels.emailDuplicate)
        await expect.element(emails.nth(1)).toHaveAttribute('aria-invalid', 'false')
        await expect.element(emails.nth(3)).toHaveAccessibleDescription(labels.emailDuplicate)
        await expect.element(names.nth(0)).toHaveValue('First')

        await screen.getByRole('button', { name: labels.remove.replace('{number}', '4') }).click()
        await expect.element(emails.nth(0)).toHaveAttribute('aria-invalid', 'false')
        await expect.element(emails.nth(1)).toHaveAttribute('aria-invalid', 'false')
        await expect.element(emails.nth(0)).toHaveValue('  "Team@Office"@Example.ORG  ')
        await expect.element(emails.nth(1)).toHaveValue('fixed@example.org')
        await expect.element(names.nth(1)).toHaveValue('Second')
    },
)

it.each<Locale>(['ru', 'en'])(
    'позволяет управлять строками клавиатурой на экране 320px без горизонтального переполнения на %s',
    async (locale) => {
        await page.viewport(320, 700)

        try {
            const labels = getMessages(locale).registration
            const screen = await render(registrationForm(labels))
            const self = screen.getByRole('radio', { name: labels.self, exact: true })
            self.element().focus()
            await userEvent.keyboard('{ArrowDown}')
            await expect
                .element(screen.getByRole('radio', { name: labels.group, exact: true }))
                .toBeChecked()
            const add = screen.getByRole('button', { name: labels.add })

            for (let count = 2; count <= 5; count += 1) {
                add.element().focus()
                await userEvent.keyboard('{Enter}')
            }

            await expect.element(add).toBeDisabled()
            const name = screen.getByRole('textbox', { name: labels.name, exact: true }).nth(4)
            await name.fill(' ')
            await userEvent.keyboard('{Tab}')
            await expect.element(name).toHaveAccessibleDescription(labels.nameRequired)
            const remove = screen.getByRole('button', {
                name: labels.remove.replace('{number}', '5'),
            })
            await expect.element(remove).toBeVisible()
            await expect
                .element(screen.getByRole('textbox', { name: labels.email, exact: true }).nth(4))
                .toBeVisible()
            const form = screen.getByRole('form', { name: labels.title }).element()
            expect(form.scrollWidth).toBeLessThanOrEqual(form.clientWidth)
            expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(window.innerWidth)
            remove.element().focus()
            await userEvent.keyboard('{Enter}')
            await expect
                .element(screen.getByRole('textbox', { name: labels.name, exact: true }).nth(3))
                .toHaveFocus()
            await expect.element(add).toBeEnabled()
        } finally {
            await page.viewport(1280, 720)
        }
    },
)

it.each(['expired', 'cancelled'])(
    'opens a new form when the previous seat is %s',
    async (effectiveStatus) => {
        const groupId = '019b1000-0000-7000-8000-000000000004'
        sessionStorage.setItem(
            participantOperationContextKey,
            JSON.stringify({
                version: 1,
                status: 'accepted',
                key: recoveryKey,
                eventId: 'event-42',
                ownerUserId,
                groupId,
            }),
        )
        const request = vi.fn<typeof fetch>().mockImplementation(async (url) =>
            requestUrl(url).endsWith('/payment-status')
                ? Response.json({
                      eventId: 'event-42',
                      groupId,
                      amountMinor: 0,
                      currency: 'RUB',
                      paymentVersion: 1,
                      holdExpiresAt: null,
                      payment: null,
                      offer: null,
                      seats: [
                          {
                              registrationId: ownerUserId,
                              status:
                                  effectiveStatus === 'expired' ? 'pending_payment' : 'cancelled',
                              effectiveStatus,
                              amountMinor: 10_000,
                              currency: 'RUB',
                          },
                      ],
                  })
                : new Response(null, { status: 401 }),
        )
        vi.stubGlobal('fetch', request)
        const labels = getMessages('en').registration
        const screen = await render(registrationForm(labels, ownerUserId, 'self'))
        await expect
            .poll(() =>
                request.mock.calls.some(([url]) => requestUrl(url).endsWith('/payment-status')),
            )
            .toBe(true)
        await expect
            .element(screen.getByRole('textbox', { name: labels.name, exact: true }))
            .toBeVisible()
        expect(sessionStorage.getItem(participantOperationContextKey)).toBeNull()
        expect(
            request.mock.calls.every(([, options]) => (options?.method ?? 'GET') === 'GET'),
        ).toBe(true)
    },
)

it.each(['cabinet', 'checkout'])('после подачи заявки открывает %s', async (destination) => {
    const labels = getMessages('ru').registration
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url) => {
            if (url !== '/api/participant/registrations') {
                return new Response(null, { status: 401 })
            }

            const accepted = (await acceptedResponse('new-group').json()) as Record<string, unknown>
            return Response.json(
                {
                    ...accepted,
                    amountMinor: destination === 'checkout' ? 10_000 : 0,
                    holdExpiresAt: destination === 'checkout' ? '2099-12-01T10:15:00Z' : null,
                },
                { status: 201 },
            )
        }),
    )
    const screen = await render(
        <ParticipantSessionContext value={testSession(ownerUserId)}>
            <RegistrationForm locale="ru" initialMode="group" eventId="event-42" labels={labels} />
        </ParticipantSessionContext>,
    )
    await screen.getByRole('textbox', { name: labels.name, exact: true }).fill('Иван')
    await screen.getByRole('textbox', { name: labels.email, exact: true }).fill('ivan@example.test')
    await screen.getByRole('button', { name: labels.submit }).click()
    await expect
        .poll(() => nextRouterMock.replace)
        .toHaveBeenCalledWith(
            destination === 'checkout'
                ? '/ru/event-registrations/new-group/checkout'
                : '/ru/cabinet/event-registrations/new-group',
        )
})
