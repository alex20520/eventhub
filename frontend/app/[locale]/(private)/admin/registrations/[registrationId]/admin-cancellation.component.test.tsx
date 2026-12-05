import type {
    CancellationConsequence,
    CancelRegistrationResponse,
    RegistrationHistoryPage,
} from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { page, userEvent } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { getHistoryMessages } from '#/modules/management/history-messages'
import { cancellationOperationContextKey } from '#/modules/participant-session/operation-context'
import { ParticipantSessionBoundary } from '#/modules/participant-session/participant-session-boundary'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { render, TestQuerySnapshot, testSession } from '#/tests/participant-query-harness'
import { formatDateTime } from '#/utils/date'
import { AdminCancellation } from '@/[locale]/(private)/admin/registrations/[registrationId]/admin-cancellation'
import { RegistrationHistoryReader } from '@/[locale]/(private)/admin/registrations/[registrationId]/registration-history-reader'

const owner = '019b1000-0000-7000-8000-000000000001'
const id = '019b1000-0000-7000-8000-000000000003'
const groupId = '019b1000-0000-7000-8000-000000000004'

function snapshot(
    status: CancellationConsequence['status'] = 'full_refund',
): RegistrationHistoryPage {
    return {
        registration: {
            registrationId: id,
            groupId,
            eventId: 'event',
            isGroupAuthor: false,
            participant: { name: 'Selected participant', email: 'selected@example.test' },
            event: {
                title: 'Fresh event',
                url: '/event',
                startsAt: '2099-12-12T07:00:00Z',
                endsAt: null,
                timezone: 'Asia/Tokyo',
                published: true,
                lastReschedule: null,
            },
            status: 'confirmed',
            createdAt: '2026-11-18T11:32:00Z',
            holdExpiresAt: null,
            amountMinor: status === 'not_required' ? 0 : '9007199254740993',
            currency: status === 'not_required' ? null : 'RUB',
            cancellation: null,
            financial: null,
            refund: null,
            payment:
                status === 'not_required'
                    ? null
                    : [
                          {
                              paymentId: groupId,
                              amountMinor: '9007199254740993',
                              currency: 'RUB',
                              status: 'succeeded',
                              capturedAt: '2026-11-18T11:33:08Z',
                              accountedAt: '2026-11-18T11:35:10Z',
                              signedSuccessReceivedAt: '2026-11-18T11:35:09Z',
                              reviewStatus: 'not_required',
                          },
                      ],
            actions: {
                pay: null,
                cancel: {
                    allowed: true,
                    reason: null,
                    cutoffAt: '2099-12-12T06:45:00Z',
                    financialConsequence: {
                        status,
                        reason: status === 'not_required' ? 'free_seat' : null,
                        amountMinor: {
                            full_refund: '9007199254740993',
                            awaiting_reconciliation: null,
                            no_refund: 0,
                            not_required: 0,
                        }[status],
                        currency: status === 'not_required' ? null : 'RUB',
                    },
                },
            },
        },
        pagination: { page: 1, totalItems: 0, pageSize: 20 },
        timeline: [],
    }
}

async function view(locale: Locale = 'ru') {
    await render(
        <ParticipantSessionContext value={testSession(owner)}>
            <AdminCancellation registrationId={id} locale={locale} />
        </ParticipantSessionContext>,
    )
    const labels = getMessages(locale).cabinet.cancellationPreview
    await page.getByRole('button', { name: labels.open, exact: true }).click()
    return page.getByRole('dialog', { name: labels.adminTitle })
}

async function expectHiddenCancellationAnnouncement(locale: Locale) {
    const announcement = page.getByText(getMessages(locale).status.states.bookingCancelled, {
        exact: true,
    })
    await expect.element(announcement).toHaveFocus()
    await expect.element(announcement).toHaveRole('status')
    const element = announcement.element()
    expect(element.closest('[aria-hidden="true"], [hidden]')).toBeNull()
    const style = getComputedStyle(element)
    expect(style.display).not.toBe('none')
    expect(style.visibility).toBe('visible')
    expect(style.position).toBe('absolute')
    expect(style.overflow).toBe('hidden')
    expect(element.getBoundingClientRect().width).toBe(1)
    expect(element.getBoundingClientRect().height).toBe(1)
    expect(style.clipPath).toBe('inset(50%)')

    const heading = page.getByRole('heading', {
        name: getHistoryMessages(locale).title,
        exact: true,
    })
    const eyebrow = heading.element().previousElementSibling

    if (!(eyebrow instanceof HTMLElement)) {
        throw new TypeError('Expected the registration ID above the heading')
    }

    expect(eyebrow.textContent).toBe(id)
    await expect.element(eyebrow).toBeVisible()
    await expect
        .element(page.getByRole('region', { name: getHistoryMessages(locale).details }))
        .toMatchTextContent(id)
}

beforeEach(() => sessionStorage.removeItem(cancellationOperationContextKey))
afterEach(async () => {
    sessionStorage.removeItem(cancellationOperationContextKey)
    document.documentElement.removeAttribute('data-theme')
    await page.viewport(1280, 720)
})

it('d03 открывает D04 и блокирует POST до свежего history выбранного места', async () => {
    let release!: (response: Response) => void
    const pending = new Promise<Response>((resolve) => {
        release = resolve
    })
    const fetch = vi.spyOn(globalThis, 'fetch').mockImplementation(async () => {
        const response = await pending
        return response.clone()
    })
    const locale = 'ru'
    const labels = getMessages(locale).cabinet.cancellationPreview
    await render(
        <ParticipantSessionContext value={testSession(owner)}>
            <TestQuerySnapshot
                queryKey={participantKeys.registrationHistory(owner, locale, id, 1)}
                data={snapshot('no_refund')}
            >
                <RegistrationHistoryReader
                    locale={locale}
                    registrationId={id}
                    page={1}
                    listPage={4}
                    status="all"
                />
            </TestQuerySnapshot>
        </ParticipantSessionContext>,
    )
    const trigger = page.getByRole('button', { name: labels.open, exact: true })
    await trigger.click()
    const dialog = page.getByRole('dialog', { name: labels.adminTitle })
    const confirm = dialog.getByRole('button', { name: labels.confirm, exact: true })
    await expect.element(confirm).toBeDisabled()
    expect(fetch.mock.calls.length).toBeGreaterThanOrEqual(1)
    expect(fetch.mock.calls[0]?.[0]).toBe(
        `/api/participant/management-registrations/${id}/history?locale=ru&page=1`,
    )
    expect(fetch.mock.calls[0]?.[1]).toMatchObject({
        method: 'GET',
        cache: 'no-store',
        headers: { 'x-participant-owner-id': owner },
    })
    release(Response.json(snapshot('full_refund')))
    await expect.element(confirm).toBeEnabled()
    await expect
        .element(dialog.getByRole('region', { name: labels.forecast }))
        .toMatchTextContent(labels.outcomes.full_refund)
    expect(dialog.element().textContent).not.toContain(labels.outcomes.no_refund)
    await userEvent.keyboard('{Escape}')
    await expect.element(trigger).toHaveFocus()
    expect(fetch.mock.calls.every(([, options]) => options?.method === 'GET')).toBe(true)
})

it.each(['preview', 'command'] as const)(
    'убирает карточку и диалог после отзыва роли: %s',
    async (stage) => {
        const fetch = vi
            .spyOn(globalThis, 'fetch')
            .mockImplementation(async (_url, options) =>
                stage === 'command' && options?.method !== 'POST'
                    ? Response.json(snapshot())
                    : Response.json({ error: { code: 'forbidden' } }, { status: 403 }),
            )
        await render(
            <ParticipantSessionContext value={testSession(owner)}>
                <TestQuerySnapshot
                    queryKey={participantKeys.registrationHistory(owner, 'ru', id, 1)}
                    data={snapshot()}
                >
                    <RegistrationHistoryReader
                        locale="ru"
                        registrationId={id}
                        page={1}
                        listPage={1}
                        status="confirmed"
                    />
                </TestQuerySnapshot>
            </ParticipantSessionContext>,
        )
        const labels = getMessages('ru')
        await expect
            .element(page.getByText('Selected participant · selected@example.test'))
            .toBeVisible()
        await page
            .getByRole('button', { name: labels.cabinet.cancellationPreview.open, exact: true })
            .click()

        if (stage === 'command') {
            const confirm = page.getByRole('dialog').getByRole('button', {
                name: labels.cabinet.cancellationPreview.confirm,
                exact: true,
            })
            await confirm.click()
        }

        await expect.element(page.getByRole('alert')).toHaveTextContent(labels.management.forbidden)
        await expect
            .element(page.getByText('Selected participant · selected@example.test'))
            .not.toBeInTheDocument()
        await expect.element(page.getByRole('dialog')).not.toBeInTheDocument()
        expect(fetch.mock.calls.filter(([, options]) => options?.method === 'POST')).toHaveLength(
            stage === 'command' ? 1 : 0,
        )
        expect(sessionStorage.getItem(cancellationOperationContextKey)).toBeNull()
    },
)

const financialCases = (['ru', 'en'] as const).flatMap((locale) =>
    (['not_required', 'full_refund', 'no_refund', 'awaiting_reconciliation'] as const).map(
        (status) => ({ locale, status }),
    ),
)

it.each(financialCases)(
    '$locale $status: выбранное место, доля и плательщик, без клиентского расчёта возврата',
    async ({ locale, status }) => {
        const data = snapshot(status)
        const fetch = vi.spyOn(globalThis, 'fetch').mockResolvedValue(Response.json(data))
        const dialog = await view(locale)
        const text = getMessages(locale).cabinet.cancellationPreview
        const notice = dialog.getByRole('region', { name: text.forecast })
        await expect.element(notice).toMatchTextContent(text.outcomes[status])
        await expect.element(notice).toMatchTextContent(text.payer)
        await expect
            .element(notice)
            .toMatchTextContent(
                text.share
                    .replace('{amount}', eventPrice(data.registration, locale))
                    .replaceAll(/\s/g, ' '),
            )
        expect(dialog.element().textContent).toContain(id)
        expect(dialog.element().textContent).toContain('Selected participant')
        expect(dialog.element().textContent).toContain(text.release)

        expect(notice.element().textContent?.replaceAll(/\D/g, '')).toContain(
            status === 'not_required' ? '' : '9007199254740993',
        )

        await expect
            .element(dialog.getByRole('button', { name: text.confirm, exact: true }))
            .toBeEnabled()
        expect(fetch).toHaveBeenCalledTimes(1)
        expect(fetch.mock.calls.every(([, options]) => options?.method === 'GET')).toBe(true)
    },
)

it.each(['denied', 'missing_forecast', 'wrong_seat', 'forbidden', 'failed', 'invalid'])(
    'неподтверждённые условия %s исключают отправку',
    async (kind) => {
        const data = snapshot()

        if (kind === 'denied') {
            data.registration.actions.cancel.allowed = false
            data.registration.actions.cancel.reason = 'cancellation_closed'
        }

        if (kind === 'missing_forecast') {
            data.registration.actions.cancel.financialConsequence = null
        }

        if (kind === 'wrong_seat') {
            data.registration.registrationId = groupId
        }

        const errorStatus = new Map([
            ['forbidden', 403],
            ['failed', 503],
        ]).get(kind)
        const response =
            errorStatus === undefined
                ? Response.json(kind === 'invalid' ? {} : data)
                : new Response(null, { status: errorStatus })
        const fetch = vi.spyOn(globalThis, 'fetch').mockResolvedValue(response)
        const dialog = await view()
        const labels = getMessages('ru').cabinet
        const explanation =
            kind === 'denied'
                ? dialog.getByText(labels.actions.cancelReasons.cancellation_closed)
                : dialog.getByRole('alert')
        const message =
            new Map([
                ['denied', labels.actions.cancelReasons.cancellation_closed],
                ['missing_forecast', labels.cancellationPreview.missing],
            ]).get(kind) ?? labels.cancellationPreview.failed
        await expect.element(explanation).toBeVisible()
        await expect.element(explanation).toMatchTextContent(message)
        await expect
            .element(
                dialog.getByRole('button', {
                    name: labels.cancellationPreview.confirm,
                    exact: true,
                }),
            )
            .toBeDisabled()
        await userEvent.keyboard('{Escape}')
        expect(fetch).toHaveBeenCalledTimes(1)
    },
)

it('повторное открытие читает новые условия, Escape возвращает фокус', async () => {
    const denied = snapshot()
    denied.registration.actions.cancel.allowed = false
    denied.registration.actions.cancel.reason = 'cancellation_closed'
    const fetch = vi
        .spyOn(globalThis, 'fetch')
        .mockResolvedValueOnce(Response.json(snapshot()))
        .mockResolvedValueOnce(Response.json(denied))
    const dialog = await view()
    const labels = getMessages('ru').cabinet
    const keep = dialog
        .getByRole('button', { name: labels.cancellationPreview.keep, exact: true })
        .last()
    await expect.element(keep).toHaveFocus()
    await expect
        .element(
            dialog.getByRole('button', { name: labels.cancellationPreview.confirm, exact: true }),
        )
        .toBeEnabled()
    await userEvent.keyboard('{Escape}')
    const trigger = page.getByRole('button', { name: labels.cancellationPreview.open, exact: true })
    await expect.element(trigger).toHaveFocus()
    await trigger.click()
    await expect
        .element(dialog.getByText(labels.actions.cancelReasons.cancellation_closed))
        .toBeVisible()
    await expect
        .element(
            dialog.getByRole('button', { name: labels.cancellationPreview.confirm, exact: true }),
        )
        .toBeDisabled()
    expect(fetch).toHaveBeenCalledTimes(2)
})

it.each([
    ['ru', 'light'],
    ['ru', 'dark'],
    ['en', 'light'],
    ['en', 'dark'],
] as const)(
    'd04 %s %s: общая типографика, длинные значения и доступные действия на пяти ширинах',
    async (locale, theme) => {
        document.documentElement.setAttribute('data-theme', theme)
        const data = snapshot()
        data.registration.event.title = 'EventHubConference'.repeat(20)
        data.registration.participant.name = 'Participant'.repeat(20)
        data.registration.participant.email = `${'long'.repeat(22)}@example.test`
        vi.spyOn(globalThis, 'fetch').mockImplementation(async () => Response.json(data))
        const dialog = await view(locale)
        const labels = getMessages(locale).cabinet.cancellationPreview
        await expect
            .element(dialog.getByRole('button', { name: labels.confirm, exact: true }))
            .toBeEnabled()

        for (const width of [320, 390, 768, 1440, 1920]) {
            await page.viewport(width, 1000)
            const box = dialog.element().getBoundingClientRect()
            expect(box.left).toBeGreaterThanOrEqual(0)
            expect(box.right).toBeLessThanOrEqual(width)
            expect(dialog.element().scrollWidth).toBeLessThanOrEqual(dialog.element().clientWidth)

            for (const element of dialog.element().querySelectorAll('p, time, button')) {
                const style = getComputedStyle(element)
                expect(style.fontSize).toBe('14px')
                expect(style.lineHeight).toBe('20px')
                expect(style.fontFamily).toContain('Manrope')
            }

            for (const button of dialog.element().querySelectorAll('button')) {
                expect((button as HTMLElement).offsetHeight).toBeGreaterThanOrEqual(44)
            }
        }
    },
)

it('подтверждение использует существующую защищённую команду и один UUID без тела', async () => {
    const fetch = vi.spyOn(globalThis, 'fetch').mockImplementation(async (_url, init) => {
        if (init?.method !== 'POST') {
            return Response.json(snapshot())
        }
        return Response.json(
            { error: { code: 'cancellation_closed', message: 'closed', details: {} } },
            { status: 409 },
        )
    })
    const dialog = await view()
    const text = getMessages('ru').cabinet
    const confirm = dialog.getByRole('button', {
        name: text.cancellationPreview.confirm,
        exact: true,
    })
    await expect.element(confirm).toBeEnabled()
    await confirm.click()
    await expect
        .poll(() => fetch.mock.calls.filter(([, init]) => init?.method === 'POST').length)
        .toBe(1)
    const [url, options] = fetch.mock.calls.find(([, init]) => init?.method === 'POST')!
    expect(url).toBe(`/api/participant/registrations/${id}/cancellation`)
    expect(options?.body).toBeUndefined()
    expect(new Headers(options?.headers).get('Idempotency-Key')).toMatch(
        /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/,
    )
    expect(new Headers(options?.headers).get('x-participant-owner-id')).toBe(owner)
    await expect
        .element(dialog.getByRole('alert'))
        .toMatchTextContent(text.actions.cancelReasons.cancellation_closed)
})

const decisions = [
    [
        'ровно 15 минут',
        '2030-01-15T11:45:00Z',
        '2030-01-15T12:00:00Z',
        '2030-01-15T11:00:00Z',
        'less_than_24h',
        'no_refund',
    ],
    [
        'больше 24 часов',
        '2030-01-15T11:59:59Z',
        '2030-01-16T12:00:00Z',
        '2030-01-15T11:00:00Z',
        'at_or_before_24h',
        'refund_pending',
    ],
    [
        'ровно 24 часа',
        '2030-01-15T12:00:00Z',
        '2030-01-16T12:00:00Z',
        '2030-01-15T11:00:00Z',
        'at_or_before_24h',
        'refund_pending',
    ],
    [
        'меньше 24 часов',
        '2030-01-15T12:00:01Z',
        '2030-01-16T12:00:00Z',
        '2030-01-15T11:00:00Z',
        'less_than_24h',
        'no_refund',
    ],
    [
        'списание равно отмене на границе 24 часов',
        '2030-01-15T12:00:00.750000Z',
        '2030-01-16T12:00:00.750000Z',
        '2030-01-15T12:00:00.750000Z',
        'at_or_before_24h',
        'refund_pending',
    ],
    [
        'списание равно отмене внутри 24 часов',
        '2030-01-15T12:00:00.750001Z',
        '2030-01-16T12:00:00.750000Z',
        '2030-01-15T12:00:00.750001Z',
        'less_than_24h',
        'no_refund',
    ],
    [
        'позднее списание внутри 24 часов',
        '2030-01-15T12:00:00.250000Z',
        '2030-01-16T11:00:00Z',
        '2030-01-15T12:00:00.750000Z',
        'less_than_24h',
        'refund_pending',
    ],
] as const

it.each(['ru', 'en'] as const)(
    'после reload восстанавливает отмену без видимого объявления: %s',
    async (locale) => {
        const data = snapshot('not_required')
        data.registration = {
            ...data.registration,
            status: 'cancelled',
            cancellation: {
                cancellationId: '019b1000-0000-7000-8000-000000000010',
                registrationId: id,
                groupId,
                status: 'cancelled',
                cancelledAt: '2026-12-01T10:00:00Z',
                startsAtAtCancellation: data.registration.event.startsAt,
                refundWindow: 'at_or_before_24h',
                actorId: owner,
            },
            financial: { status: 'not_required', reason: 'free_seat', payments: [], refunds: [] },
        }
        sessionStorage.setItem(
            cancellationOperationContextKey,
            JSON.stringify({
                ownerUserId: owner,
                cancellations: [
                    {
                        registrationId: id,
                        key: '019b1000-0000-7000-8000-000000000012',
                        pending: true,
                        retryAt: null,
                    },
                ],
            }),
        )
        const fetch = vi
            .spyOn(globalThis, 'fetch')
            .mockImplementation(async () => Response.json(data))
        await render(
            <ParticipantSessionContext value={testSession(owner)}>
                <TestQuerySnapshot
                    queryKey={participantKeys.registrationHistory(owner, locale, id, 1)}
                    data={data}
                >
                    <RegistrationHistoryReader
                        locale={locale}
                        registrationId={id}
                        page={1}
                        listPage={1}
                        status="confirmed"
                    />
                </TestQuerySnapshot>
            </ParticipantSessionContext>,
        )
        await expect.poll(() => sessionStorage.getItem(cancellationOperationContextKey)).toBeNull()
        await expectHiddenCancellationAnnouncement(locale)
        await expect
            .element(page.getByRole('region', { name: getMessages(locale).management.statusLabel }))
            .toMatchTextContent(getMessages(locale).management.statuses.cancelled)
        expect(fetch.mock.calls.length).toBeGreaterThanOrEqual(1)
        expect(
            fetch.mock.calls.every(
                ([url, init]) =>
                    typeof url === 'string' && url.includes('/history?') && init?.method === 'GET',
            ),
        ).toBe(true)
    },
)

it('через общую границу сессии удаляет ключ прежнего аккаунта до административного GET и команды', async () => {
    sessionStorage.setItem(
        cancellationOperationContextKey,
        JSON.stringify({
            ownerUserId: owner,
            cancellations: [
                {
                    registrationId: id,
                    key: '019b1000-0000-7000-8000-000000000012',
                    pending: true,
                    retryAt: null,
                },
            ],
        }),
    )
    let reads = 0
    const fetch = vi.spyOn(globalThis, 'fetch').mockImplementation(async () => {
        reads += 1
        return Response.json({
            user: { id: reads === 1 ? owner : groupId, email: 'admin@example.test' },
            expiresAt: '2099-01-01T00:00:00Z',
        })
    })
    await render(
        <ParticipantSessionBoundary
            labels={getMessages('ru').auth}
            returnPath={`/ru/admin/registrations/${id}`}
        >
            <AdminCancellation locale="ru" registrationId={id} />
        </ParticipantSessionBoundary>,
    )
    await expect.poll(() => sessionStorage.getItem(cancellationOperationContextKey)).toBeNull()
    expect(fetch.mock.calls.length).toBeGreaterThanOrEqual(2)
    expect(fetch.mock.calls.every(([url]) => url === '/api/participant/session')).toBe(true)
})

it.each([
    ['ru', 'late'],
    ['ru', 'error'],
    ['ru', 'refreshed'],
    ['en', 'late'],
    ['en', 'error'],
    ['en', 'refreshed'],
] as const)(
    'сохраняет изменившееся решение, основание, снимок отмены и фокус после D04: %s %s',
    async (locale, failure) => {
        const data = snapshot('full_refund')
        const result: CancelRegistrationResponse = {
            cancellation: {
                cancellationId: '019b1000-0000-7000-8000-000000000010',
                registrationId: id,
                groupId,
                status: 'cancelled',
                cancelledAt: '2026-12-01T10:00:00Z',
                startsAtAtCancellation: '2026-12-01T10:15:00Z',
                refundWindow: 'less_than_24h',
                actorId: owner,
            },
            financial: {
                status: 'no_refund',
                reason: 'less_than_24_hours',
                payments: data.registration.payment!,
                refunds: [],
            },
            refunds: [],
        }
        const oldRead = Promise.withResolvers<Response>()
        let reads = 0
        const fetch = vi.spyOn(globalThis, 'fetch').mockImplementation(async (_url, init) => {
            if (init?.method === 'POST') {
                return Response.json(result)
            }

            reads += 1

            if (reads === 1) {
                return oldRead.promise
            }

            if (reads === 2 || failure === 'late') {
                return Response.json(data)
            }

            if (failure === 'refreshed') {
                return Response.json({
                    ...data,
                    registration: {
                        ...data.registration,
                        status: 'cancelled',
                        cancellation: result.cancellation,
                        financial: result.financial,
                        refund: null,
                    },
                })
            }
            throw new Error('refresh offline')
        })
        await render(
            <ParticipantSessionContext value={testSession(owner)}>
                <TestQuerySnapshot
                    queryKey={participantKeys.registrationHistory(owner, locale, id, 1)}
                    data={data}
                >
                    <RegistrationHistoryReader
                        locale={locale}
                        registrationId={id}
                        page={1}
                        listPage={1}
                        status="confirmed"
                    />
                </TestQuerySnapshot>
            </ParticipantSessionContext>,
        )
        const labels = getMessages(locale)
        const text = getHistoryMessages(locale)
        globalThis.dispatchEvent(new Event('blur'))
        globalThis.dispatchEvent(new Event('focus'))
        await page
            .getByRole('button', { name: labels.cabinet.cancellationPreview.open, exact: true })
            .click()
        const confirm = page
            .getByRole('dialog')
            .getByRole('button', { name: labels.cabinet.cancellationPreview.confirm, exact: true })
        await expect.element(confirm).toBeEnabled()
        await confirm.click()
        const status = page.getByRole('region', { name: labels.management.statusLabel })
        await expect.element(status).toMatchTextContent(labels.management.statuses.cancelled)
        oldRead.resolve(Response.json(data))
        await expect.element(status).toMatchTextContent(labels.management.statuses.cancelled)
        const money = page.getByRole('region', { name: text.money })
        await expect
            .element(money)
            .toMatchTextContent(labels.cabinet.cancellationResult.outcomes.no_refund)
        await expectHiddenCancellationAnnouncement(locale)
        await expect.element(page.getByRole('dialog')).not.toBeInTheDocument()
        await expect
            .element(page.getByRole('region', { name: `${labels.management.payment} ${groupId}` }))
            .toMatchTextContent(labels.management.paymentStates.succeeded)

        await expect
            .poll(() => page.getByRole('alert').query()?.textContent ?? null)
            .toBe(failure === 'error' ? text.stale : null)
        await expect.poll(() => reads).toBeGreaterThanOrEqual(3)
        await expectHiddenCancellationAnnouncement(locale)

        const saved = page.getByRole('region', { name: labels.cabinet.cancellationSnapshot.title })
        await expect.element(saved).toBeVisible()

        for (const date of [
            result.cancellation.cancelledAt,
            result.cancellation.startsAtAtCancellation,
        ]) {
            await expect
                .element(
                    saved.getByText(formatDateTime(new Date(date), locale, 'UTC'), { exact: true }),
                )
                .toBeVisible()
        }

        expect(
            Array.from(saved.element().querySelectorAll('time'), (time) => time.dateTime),
        ).toStrictEqual([
            result.cancellation.cancelledAt,
            result.cancellation.startsAtAtCancellation,
        ])
        await expect
            .element(saved)
            .toMatchTextContent(labels.cabinet.cancellationSnapshot.windows.less_than_24h)
        await expect
            .element(money)
            .toMatchTextContent(labels.cabinet.cancellationResult.reasons.less_than_24_hours)
        await expect.element(saved).not.toMatchTextContent('2099')
        await expect
            .element(money)
            .not.toMatchTextContent(labels.cabinet.cancellationPreview.outcomes.full_refund)
        expect(fetch.mock.calls.filter(([, init]) => init?.method === 'POST')).toHaveLength(1)
    },
)

it.each(decisions)(
    'результат сервера в D03 после D04: %s',
    async (_name, cancelledAt, startsAt, capturedAt, refundWindow, status) => {
        const data = snapshot()
        const refund = {
            refundId: '019b1000-0000-7000-8000-000000000011',
            paymentId: groupId,
            status: 'reserved' as const,
            reason: 'cancelled_share' as const,
            amountMinor: '9007199254740993',
            currency: 'RUB',
        }
        const refunds = status === 'refund_pending' ? [refund] : []
        const result: CancelRegistrationResponse = {
            cancellation: {
                cancellationId: '019b1000-0000-7000-8000-000000000010',
                registrationId: id,
                groupId,
                status: 'cancelled',
                cancelledAt,
                startsAtAtCancellation: startsAt,
                refundWindow,
                actorId: owner,
            },
            financial: {
                status,
                reason: status === 'no_refund' ? 'less_than_24_hours' : null,
                payments: [{ ...data.registration.payment![0]!, capturedAt }],
                refunds,
            },
            refunds,
        }
        const fetch = vi
            .spyOn(globalThis, 'fetch')
            .mockImplementation(async (_url, init) =>
                Response.json(init?.method === 'POST' ? result : data),
            )
        await render(
            <ParticipantSessionContext value={testSession(owner)}>
                <TestQuerySnapshot
                    queryKey={participantKeys.registrationHistory(owner, 'ru', id, 1)}
                    data={data}
                >
                    <RegistrationHistoryReader
                        locale="ru"
                        registrationId={id}
                        page={1}
                        listPage={1}
                        status="all"
                    />
                </TestQuerySnapshot>
            </ParticipantSessionContext>,
        )
        const { cabinet, management } = getMessages('ru')
        await page
            .getByRole('button', { name: cabinet.cancellationPreview.open, exact: true })
            .click()
        const dialog = page.getByRole('dialog', { name: cabinet.cancellationPreview.adminTitle })
        const confirm = dialog.getByRole('button', {
            name: cabinet.cancellationPreview.confirm,
            exact: true,
        })
        await expect.element(confirm).toBeEnabled()
        await confirm.click()

        const money = page.getByRole('region', { name: getHistoryMessages('ru').money })
        await expect.element(money).toMatchTextContent(cabinet.cancellationResult.outcomes[status])
        await expect
            .element(page.getByRole('region', { name: management.statusLabel }))
            .toMatchTextContent(management.statuses.cancelled)
        await expect.element(page.getByRole('dialog')).not.toBeInTheDocument()
        const refundSection = money
            .getByRole('heading', { name: management.refund, exact: true })
            .element().parentElement!
        expect(refundSection.textContent?.includes(eventPrice(refund, 'ru'))).toBe(
            refunds.length > 0,
        )
        expect(refundSection.textContent?.includes(cabinet.place.refundPayer)).toBe(
            refunds.length > 0,
        )
        expect(money.element().textContent).not.toContain(
            cabinet.cancellationPreview.outcomes.full_refund,
        )
        const posts = fetch.mock.calls.filter(([, init]) => init?.method === 'POST')
        expect(posts).toHaveLength(1)
        const [url, options] = posts[0]!
        expect(url).toBe(`/api/participant/registrations/${id}/cancellation`)
        expect(options?.body).toBeUndefined()
        expect(new Headers(options?.headers).get('Idempotency-Key')).toMatch(
            /^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/,
        )
        expect(new Headers(options?.headers).has('Authorization')).toBe(false)
    },
)
