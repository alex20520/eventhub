import { expect, it, vi } from 'vitest'
import { page } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { render, TestQuerySnapshot, testSession } from '#/tests/participant-query-harness'

import { ManagementParticipantsReader } from './management-participants-reader'

const session = testSession('organizer')
const cases = [403, 404].map((statusCode) => ({
    statusCode,
    context: {
        ...session,
        runProtected: vi.fn(async () => new Response(null, { status: statusCode })),
    },
}))

it.each(cases)(
    'убирает персональные данные при ответе $statusCode',
    async ({ context, statusCode }) => {
        const labels = getMessages('ru').management
        await render(
            <ParticipantSessionContext.Provider value={context}>
                <TestQuerySnapshot
                    queryKey={participantKeys.managementParticipants(
                        session.ownerUserId,
                        'organizer',
                        'ru',
                        '23',
                        1,
                        'confirmed',
                    )}
                    data={{
                        event: { title: 'Митап' },
                        items: [
                            {
                                registrationId: 'seat',
                                participantName: 'Анна',
                                participantEmail: 'participant@example.test',
                                status: 'confirmed',
                            },
                        ],
                        pagination: { pageSize: 20, totalItems: 1 },
                    }}
                >
                    <ManagementParticipantsReader
                        scope="organizer"
                        locale="ru"
                        eventId="23"
                        page={1}
                        status="confirmed"
                    />
                </TestQuerySnapshot>
            </ParticipantSessionContext.Provider>,
        )
        const participant = page.getByText('participant@example.test', { exact: false })
        await expect.element(participant).toBeVisible()
        await page.getByRole('button', { name: labels.refreshParticipants }).click()
        await expect
            .element(page.getByRole('alert'))
            .toHaveTextContent(statusCode === 403 ? labels.forbidden : labels.missingEvent)
        await expect.element(participant).not.toBeInTheDocument()
    },
)
