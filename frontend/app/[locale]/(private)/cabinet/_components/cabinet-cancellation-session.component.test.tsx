import { zMyRegistrationResponse } from '@repo/api/schemas'
import { StrictMode } from 'react'
import { afterEach, expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'

import { getMessages } from '#/i18n/messages'
import { ParticipantSessionBoundary } from '#/modules/participant-session/participant-session-boundary'
import { CabinetCancellation } from '@/[locale]/(private)/cabinet/_components/cabinet-cancellation'

const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const registrationId = '019b1000-0000-7000-8000-000000000003'

afterEach(() => sessionStorage.clear())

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
                return Response.json({ user: { id: ownerUserId } })
            }
            return Response.json(registration)
        })
        const screen = await render(
            <StrictMode>
                <ParticipantSessionBoundary
                    labels={labels.auth}
                    expectedOwnerUserId={ownerUserId}
                    returnPath={`/${locale}/cabinet/registrations/${registrationId}`}
                >
                    <CabinetCancellation registrationId={registrationId} locale={locale} />
                </ParticipantSessionBoundary>
            </StrictMode>,
        )
        await screen.getByRole('button', { name: labels.cabinet.cancellationPreview.open }).click()
        await expect.element(screen.getByText('participant@example.test')).toBeVisible()
        await expect.element(screen.getByRole('checkbox')).toBeVisible()
        expect(
            vi.mocked(fetch).mock.calls.filter(([, init]) => init?.method === 'POST'),
        ).toStrictEqual([])
    },
)
