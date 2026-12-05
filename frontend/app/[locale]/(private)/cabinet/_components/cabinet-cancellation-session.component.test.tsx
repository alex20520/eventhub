import { zMyRegistrationResponse } from '@repo/api/schemas'
import { QueryClient } from '@tanstack/react-query'
import { StrictMode } from 'react'
import { afterEach, expect, it, vi } from 'vitest'

import { getMessages } from '#/i18n/messages'
import { ParticipantSessionBoundary } from '#/modules/participant-session/participant-session-boundary'
import { render } from '#/tests/participant-query-harness'
import { CabinetCancellation } from '@/[locale]/(private)/cabinet/_components/cabinet-cancellation'
import { CabinetDetailReader } from '@/[locale]/(private)/cabinet/_components/cabinet-detail-reader'
import { groupData } from '@/[locale]/(private)/cabinet/_components/payment-result-test-data'

const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const registrationId = '019b1000-0000-7000-8000-000000000003'
const groupId = '019b1000-0000-7000-8000-000000000004'

afterEach(() => sessionStorage.clear())

it.each([
    ['ru', false],
    ['en', false],
    ['ru', true],
    ['en', true],
] as const)(
    '%s: после подтверждения отмены перечитывает карточку один раз, ошибка кабинета=%s',
    async (locale, failDetail) => {
        const labels = getMessages(locale)
        const { group } = groupData()
        const initial = zMyRegistrationResponse.parse({
            registration: {
                ...group.seats[0],
                createdAt: '2026-12-01T10:00:00Z',
                registrationId,
                groupId,
                eventId: group.eventId,
                event: group.event,
                isGroupAuthor: true,
                actions: {
                    cancel: {
                        allowed: true,
                        reason: null,
                        cutoffAt: '2030-01-01T09:45:00Z',
                        financialConsequence: {
                            status: 'not_required',
                            reason: 'free_seat',
                            amountMinor: 0,
                            currency: null,
                        },
                    },
                    pay: null,
                },
            },
        })
        const cancelled = structuredClone(initial)
        cancelled.registration.status = 'cancelled'
        cancelled.registration.cancellation = {
            cancellationId: '019b1000-0000-7000-8000-000000000022',
            registrationId,
            groupId,
            actorId: ownerUserId,
            status: 'cancelled',
            cancelledAt: '2026-12-01T10:00:00Z',
            startsAtAtCancellation: group.event.startsAt,
            refundWindow: 'at_or_before_24h',
        }
        cancelled.registration.financial = {
            status: 'not_required',
            reason: 'free_seat',
            payments: [],
            refunds: [],
        }
        cancelled.registration.actions.cancel = {
            ...initial.registration.actions.cancel,
            allowed: false,
            reason: 'cancelled',
            financialConsequence: null,
        }

        let accepted = false
        const client = new QueryClient()
        const backgroundRead = Promise.withResolvers<Response>()
        let refreshStarted = false
        let delayRead = false
        const detailReads: string[] = []
        const posts: string[] = []
        let recoveryReads = 0
        vi.mocked(fetch).mockImplementation(async (url, options) => {
            if (typeof url !== 'string') {
                throw new TypeError('Expected request URL')
            }

            if (url === '/api/participant/session') {
                return Response.json({ user: { id: ownerUserId, email: 'alpha@example.test' } })
            }

            if (options?.method === 'POST') {
                posts.push(url)
                accepted = true
                return Response.json({
                    cancellation: cancelled.registration.cancellation,
                    financial: cancelled.registration.financial,
                    refunds: [],
                })
            }

            if (url === `/api/participant/registrations/${registrationId}?locale=${locale}`) {
                if (accepted) {
                    recoveryReads += 1
                }
                return Response.json(initial)
            }

            if (!accepted) {
                if (delayRead) {
                    refreshStarted = true
                    return backgroundRead.promise
                }
                return Response.json(initial)
            }

            detailReads.push(url)
            return failDetail ? new Response(null, { status: 503 }) : Response.json(cancelled)
        })
        const screen = await render(
            <StrictMode>
                <ParticipantSessionBoundary
                    labels={labels.auth}
                    expectedOwnerUserId={ownerUserId}
                    returnPath={`/${locale}/cabinet/event-registrations/${groupId}`}
                >
                    <CabinetDetailReader kind="event" resourceId={groupId} locale={locale} />
                </ParticipantSessionBoundary>
            </StrictMode>,
            client,
        )
        await screen.getByRole('button', { name: labels.cabinet.cancellationPreview.open }).click()
        const confirm = screen
            .getByRole('dialog')
            .getByRole('button', { name: labels.cabinet.cancellationPreview.confirm })

        await expect.element(confirm).toBeEnabled()
        delayRead = true
        const refreshing = client.refetchQueries({
            predicate: (query) => query.queryKey.includes('detail'),
        })
        await expect.poll(() => refreshStarted).toBe(true)
        await confirm.click()
        expect(posts).toHaveLength(0)
        delayRead = false
        backgroundRead.resolve(Response.json(initial))
        await refreshing
        await expect.poll(() => posts.length).toBe(1)
        await expect.poll(() => detailReads.length).toBe(1)
        expect(recoveryReads).toBe(0)
        expect(detailReads).toStrictEqual([
            `/api/participant/event-registrations/${groupId}?locale=${locale}`,
        ])
        await expect
            .poll(() => screen.getByRole('alert').elements().length)
            .toBe(failDetail ? 1 : 0)
        const expectedState = failDetail
            ? labels.status.states.placeConfirmed
            : labels.status.states.bookingCancelled
        await expect
            .element(screen.getByRole('region', { name: labels.status.place, exact: true }))
            .toMatchTextContent(expectedState)

        for (const alert of screen.getByRole('alert').elements()) {
            await expect
                .element(alert)
                .toHaveTextContent(
                    `${labels.cabinet.cancellationResult.accepted} ${labels.cabinet.refreshFailed}`,
                )
        }

        await expect
            .poll(
                () =>
                    screen
                        .getByRole('region', { name: labels.cabinet.cancellationSnapshot.title })
                        .elements().length,
            )
            .toBe(failDetail ? 0 : 1)
        expect(posts).toStrictEqual([
            `/api/participant/registrations/${registrationId}/cancellation`,
        ])
        await expect.element(screen.getByRole('dialog')).not.toBeInTheDocument()
    },
)

it.each(['ru', 'en'] as const)(
    '%s: читает preview через общую сессию при повторном подключении StrictMode без POST',
    async (locale) => {
        const labels = getMessages(locale)
        const registration = zMyRegistrationResponse.parse({
            registration: {
                registrationId,
                groupId: '019b1000-0000-7000-8000-000000000004',
                eventId: 'event',
                isGroupAuthor: false,
                participant: { name: 'Participant', email: 'participant@example.test' },
                event: {
                    title: 'Event',
                    url: `/api/v1/${locale}/events/event`,
                    startsAt: '2099-12-10T12:00:00Z',
                    endsAt: null,
                    timezone: 'UTC',
                    published: true,
                    lastReschedule: null,
                },
                status: 'confirmed',
                createdAt: '2026-12-01T10:00:00Z',
                holdExpiresAt: null,
                amountMinor: 0,
                currency: null,
                cancellation: null,
                financial: null,
                payment: null,
                refund: null,
                actions: {
                    cancel: {
                        allowed: true,
                        reason: null,
                        cutoffAt: '2099-12-10T11:45:00Z',
                        financialConsequence: {
                            status: 'not_required',
                            reason: 'free_seat',
                            amountMinor: 0,
                            currency: null,
                        },
                    },
                    pay: null,
                },
            },
        })
        vi.mocked(fetch).mockImplementation(async (url) => {
            if (url === '/api/participant/session') {
                return Response.json({
                    user: { id: ownerUserId, email: 'participant@example.test' },
                })
            }
            return Response.json(registration)
        })
        const screen = await render(
            <StrictMode>
                <ParticipantSessionBoundary
                    labels={labels.auth}
                    expectedOwnerUserId={ownerUserId}
                    returnPath={`/${locale}/cabinet/event-registrations/${groupId}`}
                >
                    <CabinetCancellation registrationId={registrationId} locale={locale} />
                </ParticipantSessionBoundary>
            </StrictMode>,
        )
        await screen.getByRole('button', { name: labels.cabinet.cancellationPreview.open }).click()
        await expect.element(screen.getByText('Event · Participant')).toBeVisible()
        await expect
            .element(
                screen
                    .getByRole('dialog')
                    .getByRole('button', { name: labels.cabinet.cancellationPreview.confirm }),
            )
            .toBeEnabled()
        expect(
            vi.mocked(fetch).mock.calls.filter(([, init]) => init?.method === 'POST'),
        ).toStrictEqual([])
    },
)
