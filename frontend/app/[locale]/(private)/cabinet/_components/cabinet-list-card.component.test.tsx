import type { CancellationFinancial, MyRegistrationItem } from '@repo/api'

import { beforeEach, describe, expect, it } from 'vitest'
import { page } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { render, testSession } from '#/tests/participant-query-harness'
import { CabinetListCard } from '@/[locale]/(private)/cabinet/_components/cabinet-list-card'

function seat(
    id: string,
    name: string,
    overrides: Partial<MyRegistrationItem> = {},
): MyRegistrationItem {
    return {
        registrationId: id,
        groupId: 'group',
        eventId: 'event',
        isGroupAuthor: true,
        participant: { name, email: `${id}@example.test` },
        event: {
            title: 'Событие',
            url: '/event',
            startsAt: '2099-12-10T12:00:00Z',
            endsAt: null,
            timezone: 'Europe/Moscow',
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
                financialConsequence: null,
            },
            pay: null,
        },
        ...overrides,
    }
}

beforeEach(() => {
    sessionStorage.clear()
})

describe.each(['ru', 'en'] as const)('Статусы карточки и отмена: %s', (locale) => {
    const labels = getMessages(locale)

    it.each(['light', 'dark'])(
        'сохраняет роли и длинные данные на пяти ширинах: %s',
        async (theme) => {
            document.documentElement.dataset.theme = theme
            const own = seat('own', 'ДлинноеИмяУчастника'.repeat(12), {
                participant: {
                    name: 'ДлинноеИмяУчастника'.repeat(12),
                    email: `${'participant'.repeat(20)}@example.test`,
                },
                financial: { status: 'refund_pending', reason: null, payments: [], refunds: [] },
            })
            own.event.title = 'ДлинноеНазваниеМероприятия'.repeat(12)
            const screen = await render(
                <ParticipantSessionContext value={testSession('owner')}>
                    <main className="eventhub-container">
                        <CabinetListCard
                            item={own}
                            members={[own]}
                            ownerEmail="other@example.test"
                            locale={locale}
                        />
                    </main>
                </ParticipantSessionContext>,
            )

            try {
                for (const width of [320, 390, 768, 1440, 1920]) {
                    await page.viewport(width, 900)
                    const heading = screen.getByRole('heading', { name: own.event.title }).element()
                    expect(getComputedStyle(heading).fontSize).toBe(width < 768 ? '20px' : '22px')
                    expect(getComputedStyle(heading).fontFamily).toContain('Prata')
                    expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(width)
                    await expect
                        .element(screen.getByText(own.participant.email, { exact: true }))
                        .toBeVisible()

                    for (const element of screen.container.querySelectorAll(
                        '[data-slot="badge"], a, button',
                    )) {
                        expect(getComputedStyle(element).fontSize).toBe('14px')
                        expect(getComputedStyle(element).lineHeight).toBe('20px')
                    }
                }
            } finally {
                document.documentElement.removeAttribute('data-theme')
                await page.viewport(1280, 720)
            }
        },
    )

    it('показывает группу представителя с одним коллегой', async () => {
        const colleague = seat('guest', 'Коллега', { registrationMode: 'group' })
        const screen = await render(
            <CabinetListCard
                item={colleague}
                members={[colleague]}
                ownerEmail="owner@example.test"
                locale={locale}
            />,
        )
        await expect
            .element(screen.getByText(labels.cabinet.list.groupRepresentative))
            .toBeVisible()
        await expect.element(screen.getByRole('listitem').getByText('Коллега')).toBeVisible()
    })

    it.each([
        ['not_required', labels.cabinet.place.refundNotRequired],
        ['awaiting_reconciliation', labels.cabinet.place.reconciliation],
        ['no_refund', labels.status.states.paymentNoRefund],
        ['refund_pending', labels.status.states.paymentRefundPending],
        ['refunded', labels.status.states.paymentRefunded],
        ['refund_failed', labels.cabinet.place.refundFailed],
    ] as const)(
        'сохраняет отмену своего места и коллеги при финансовом исходе %s',
        async (status, financialLabel) => {
            const financial: CancellationFinancial = {
                status,
                reason: null,
                payments: [],
                refunds: [],
            }
            const own = seat('own', 'Автор', { status: 'cancelled', financial })
            const colleague = seat('colleague', 'Коллега', { status: 'cancelled', financial })
            const screen = await render(
                <CabinetListCard
                    item={own}
                    members={[own, colleague]}
                    ownerEmail={own.participant.email}
                    locale={locale}
                />,
            )
            const badges = [...screen.container.querySelectorAll('[data-slot="badge"]')]
            expect(
                badges.filter((badge) =>
                    badge.textContent?.includes(labels.status.states.bookingCancelled),
                ),
            ).toHaveLength(2)
            expect(
                badges.filter((badge) => badge.textContent?.includes(financialLabel)),
            ).toHaveLength(2)
        },
    )

    it('не придумывает финансовый исход без данных и сохраняет подтверждение места', async () => {
        const screen = await render(<CabinetListCard item={seat('own', 'Автор')} locale={locale} />)
        await expect
            .element(screen.getByText(labels.status.states.placeConfirmed, { exact: false }))
            .toBeVisible()
        expect(screen.container.textContent).not.toContain(
            labels.cabinet.cancellationResult.financial,
        )
        expect(
            screen.getByRole('region', { name: labels.cabinet.placeRecord.history }).elements(),
        ).toHaveLength(0)
        expect(screen.container.querySelector('time[datetime="2026-12-01T10:00:00Z"]')).toBeNull()
    })

    it('даёт кнопкам своего места и коллеги отдельные доступные имена', async () => {
        const own = seat('own', 'Автор')
        const colleague = seat('colleague', 'Коллега')
        const screen = await render(
            <ParticipantSessionContext
                value={{
                    ...testSession('owner'),
                }}
            >
                <CabinetListCard
                    item={own}
                    members={[own, colleague]}
                    ownerEmail={own.participant.email}
                    locale={locale}
                />
            </ParticipantSessionContext>,
        )

        for (const item of [own, colleague]) {
            await expect
                .element(
                    screen.getByRole('button', {
                        name: labels.cabinet.list.cancelParticipant.replace(
                            '{name}',
                            item.participant.name,
                        ),
                        exact: true,
                    }),
                )
                .toBeVisible()
        }

        expect(fetch).not.toHaveBeenCalled()
    })

    it('использует email в доступном имени, если имя участника пустое', async () => {
        const own = seat('own', '')
        const screen = await render(
            <ParticipantSessionContext
                value={{
                    ...testSession('owner'),
                }}
            >
                <CabinetListCard item={own} locale={locale} />
            </ParticipantSessionContext>,
        )
        await expect
            .element(
                screen.getByRole('button', {
                    name: labels.cabinet.list.cancelParticipant.replace(
                        '{name}',
                        own.participant.email,
                    ),
                    exact: true,
                }),
            )
            .toBeVisible()
    })
})
