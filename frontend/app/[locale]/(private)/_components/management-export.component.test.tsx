import { afterEach, expect, it, vi } from 'vitest'
import { page, userEvent } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { ParticipantSessionBoundary } from '#/modules/participant-session/participant-session-boundary'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { render, testSession } from '#/tests/participant-query-harness'

import { ManagementExport } from './management-export'

const labels = getMessages('ru').management
const session = testSession('owner')
const forbidden = vi.fn()

function view(owner = session, status = 'confirmed') {
    return (
        <ParticipantSessionContext.Provider value={owner}>
            <ManagementExport
                key={owner.ownerUserId}
                scope="organizer"
                locale="ru"
                eventId="23"
                status={status}
                onForbidden={forbidden}
            />
        </ParticipantSessionContext.Provider>
    )
}

afterEach(async () => {
    vi.restoreAllMocks()
    delete document.documentElement.dataset.theme
    await page.viewport(1280, 720)
})

const presentations = (['organizer', 'admin'] as const).flatMap((scope) =>
    (['ru', 'en'] as const).flatMap((locale) =>
        (['light', 'dark'] as const).map((theme) => ({ scope, locale, theme })),
    ),
)

it.each(presentations)(
    'использует общие роли и отступы диалога CSV: $scope $locale $theme',
    async ({ locale, scope, theme }) => {
        document.documentElement.dataset.theme = theme
        const text = getMessages(locale).management
        await render(
            <ParticipantSessionContext value={session}>
                <ManagementExport
                    {...{ scope, locale }}
                    eventId="23"
                    status="confirmed,pending_payment,expired,cancelled"
                    onForbidden={forbidden}
                />
            </ParticipantSessionContext>,
        )
        const trigger = page.getByRole('button', { name: text.exportOpen })
        await trigger.click()
        const dialog = page.getByRole('dialog', { name: text.exportTitle }).element()
        const title = page.getByRole('heading', { name: text.exportTitle }).element()
        const schema = dialog.querySelector('pre')!

        for (const width of [320, 390, 768, 1440, 1920]) {
            await page.viewport(width, 1200)
            await expect
                .poll(() => getComputedStyle(dialog).paddingTop)
                .toBe(width < 640 ? '20px' : '24px')
            const style = getComputedStyle(dialog)
            expect(style.gap).toBe('24px')
            expect(getComputedStyle(title).fontFamily).toContain('Prata')
            expect(getComputedStyle(title).fontSize).toBe(width < 768 ? '20px' : '22px')
            expect(getComputedStyle(schema).fontFamily).toContain('mono')

            for (const element of dialog.querySelectorAll(
                'p, label, pre, [data-slot="dialog-description"], [data-slot="button"]',
            )) {
                expect(getComputedStyle(element).fontSize).toBe('14px')
                expect(getComputedStyle(element).lineHeight).toBe('20px')
                expect(element.scrollWidth).toBeLessThanOrEqual(element.clientWidth + 1)
            }

            for (const element of dialog.querySelectorAll('[data-typography-preset="label"]')) {
                expect(getComputedStyle(element).fontWeight).toBe('700')
            }

            expect(dialog.getBoundingClientRect().left).toBeGreaterThanOrEqual(0)
            expect(dialog.getBoundingClientRect().right).toBeLessThanOrEqual(width)
            expect(dialog.scrollWidth).toBeLessThanOrEqual(dialog.clientWidth + 1)
        }

        await userEvent.keyboard('{Escape}')
        await expect.element(trigger).toHaveFocus()
    },
)

it('после ошибки повторяет экспорт с текущим фильтром и сообщает об успехе', async () => {
    const body = 'e-mail;имя;дата записи;статус записи\r\n'
    const fetch = vi
        .spyOn(globalThis, 'fetch')
        .mockResolvedValueOnce(
            Response.json({ error: { code: 'export_unavailable' } }, { status: 503 }),
        )
        .mockResolvedValueOnce(
            new Response(body, {
                headers: {
                    'Content-Type': 'text/csv',
                    'X-Export-Bytes': String(new Blob([body]).size),
                    'Content-Disposition':
                        'attachment; filename="participants-12345678-1234-1234-1234-123456789abc.csv"',
                },
            }),
        )
    const file = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:retry')
    vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {})
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
    const rendered = await render(view())
    await page.getByRole('button', { name: labels.exportOpen }).click()
    const download = page.getByRole('button', { name: labels.exportCsv, exact: true })
    await download.click()
    await expect.element(page.getByRole('status')).toHaveTextContent(labels.exportUnavailable)
    expect(file).not.toHaveBeenCalled()
    await expect.element(download).toBeEnabled()
    await rendered.rerender(view(session, 'cancelled'))
    await download.click()
    await expect.element(page.getByRole('status')).toHaveTextContent(labels.exportDone)
    expect(fetch).toHaveBeenCalledTimes(2)
    expect(fetch.mock.calls[1]?.[0]).toContain('status=cancelled')
    expect(file).toHaveBeenCalledTimes(1)
})

it('открывает схему без запроса и возвращает фокус после Escape', async () => {
    const fetch = vi.spyOn(globalThis, 'fetch')
    await render(view(session, 'confirmed,cancelled'))
    const trigger = page.getByRole('button', { name: labels.exportOpen })
    await trigger.click()
    const dialog = page.getByRole('dialog', { name: labels.exportTitle })
    await expect.element(dialog).toBeVisible()
    expect(dialog.element().textContent).toContain('e-mail;имя;дата записи;статус записи')
    expect(dialog.element().textContent).toContain('Подтверждена, Отменена')
    expect(fetch).not.toHaveBeenCalled()
    await userEvent.keyboard('{Escape}')
    await expect.element(dialog).not.toBeInTheDocument()
    await expect.poll(() => document.activeElement).toBe(trigger.element())
})

it.each([
    [401, 'unauthorized', labels.exportLogin],
    [403, 'forbidden', labels.forbidden],
    [409, 'export_in_progress', labels.exportBusy],
    [422, 'invalid_management_query', labels.exportFilter],
    [429, 'rate_limited', `${labels.exportRate} ${labels.exportRetry.replace('{seconds}', '7')}`],
    [503, 'export_unavailable', labels.exportUnavailable],
    [500, 'unknown', `${labels.exportFailed} EH-REQ-0123456789abcdef01234567`],
    [200, 'html', labels.exportFailed],
    [200, 'json', labels.exportFailed],
] as const)('показывает ошибку %s %s без файла', async (status, code, message) => {
    const file = vi.spyOn(URL, 'createObjectURL')
    const response =
        code === 'html'
            ? new Response('<html>')
            : Response.json(
                  { error: { code, requestId: 'EH-REQ-0123456789abcdef01234567' } },
                  { status, headers: { 'Retry-After': '7' } },
              )
    await render(view({ ...session, runProtected: async () => response }))
    await page.getByRole('button', { name: labels.exportOpen }).click()
    await page.getByRole('button', { name: labels.exportCsv }).click()
    await expect.element(page.getByRole('status')).toHaveTextContent(message)
    expect(file).not.toHaveBeenCalled()
})

it('фиксирует фильтр, передаёт один Blob и игнорирует ответ после смены владельца', async () => {
    const pending = Promise.withResolvers<Response>()
    const fetch = vi.spyOn(globalThis, 'fetch').mockReturnValueOnce(pending.promise)
    const file = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:test')
    const revoke = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {})
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
    const rendered = await render(view())
    await page.getByRole('button', { name: labels.exportOpen }).click()
    const button = page.getByRole('button', { name: labels.exportCsv })
    await button.click()
    await expect.element(button).toBeDisabled()
    await userEvent.keyboard('{Escape}')
    await expect
        .element(page.getByRole('status'))
        .toHaveTextContent(`${labels.exportPending} ${labels.statuses.confirmed}`)
    await rendered.rerender(view(session, 'expired'))
    await page.getByRole('button', { name: labels.exportOpen }).click()
    expect(page.getByRole('dialog').element().textContent).toContain(labels.statuses.confirmed)
    await expect.element(button).toBeDisabled()
    expect(fetch.mock.calls[0]?.[0]).toContain('status=confirmed')
    const csv = () =>
        new Response('e-mail;имя;дата записи;статус записи\r\n', {
            headers: {
                'Content-Type': 'text/csv',
                'X-Export-Bytes': '63',
                'Content-Disposition':
                    'attachment; filename="participants-12345678-1234-1234-1234-123456789abc.csv"',
            },
        })
    pending.resolve(csv())
    await expect.element(page.getByRole('status')).toHaveTextContent(labels.exportDone)
    expect(file).toHaveBeenCalledTimes(1)
    expect(click).toHaveBeenCalledTimes(1)
    await vi.waitFor(() => expect(revoke).toHaveBeenCalledWith('blob:test'))
    const later = Promise.withResolvers<Response>()
    fetch.mockReturnValueOnce(later.promise)
    await button.click()
    await rendered.rerender(view(testSession('other')))
    expect(fetch.mock.calls.at(-1)?.[1]?.signal?.aborted).toBe(true)
    later.resolve(csv())
    await expect.element(page.getByRole('button', { name: labels.exportOpen })).toBeEnabled()
    expect(file).toHaveBeenCalledTimes(1)
})

it.each([true, false])('отклоняет короткое тело, ошибка потока %s', async (interrupted) => {
    const file = vi.spyOn(URL, 'createObjectURL')
    const body = new ReadableStream<Uint8Array>({
        start(controller) {
            controller.enqueue(new Uint8Array([0x61]))

            if (interrupted) {
                controller.error(new Error('interrupted'))
            } else {
                controller.close()
            }
        },
    })
    const response = new Response(body, {
        headers: {
            'Content-Type': 'text/csv',
            'X-Export-Bytes': '63',
            'Content-Disposition':
                'attachment; filename="participants-12345678-1234-1234-1234-123456789abc.csv"',
        },
    })
    await render(view({ ...session, runProtected: async () => response }))
    await page.getByRole('button', { name: labels.exportOpen }).click()
    await page.getByRole('button', { name: labels.exportCsv }).click()
    await expect.element(page.getByRole('status')).toHaveTextContent(labels.exportFailed)
    expect(file).not.toHaveBeenCalled()
})

it('не передаёт готовый Blob прежнего владельца и ждёт нового нажатия после смены аккаунта', async () => {
    const body = 'e-mail;имя;дата записи;статус записи\r\n'
    const response = () =>
        new Response(body, {
            headers: {
                'Content-Type': 'text/csv',
                'X-Export-Bytes': '63',
                'Content-Disposition':
                    'attachment; filename="participants-12345678-1234-1234-1234-123456789abc.csv"',
            },
        })
    const ready = response()
    const pending = Promise.withResolvers<Blob>()
    const readBlob = vi.spyOn(ready, 'blob').mockReturnValue(pending.promise)
    const fetch = vi
        .spyOn(globalThis, 'fetch')
        .mockResolvedValueOnce(ready)
        .mockResolvedValueOnce(response())
    const create = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:current-owner')
    const revoke = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {})
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
    const screen = await render(view())
    await page.getByRole('button', { name: labels.exportOpen }).click()
    await page.getByRole('button', { name: labels.exportCsv, exact: true }).click()
    await vi.waitFor(() => expect(readBlob).toHaveBeenCalledTimes(1))
    await screen.rerender(view(testSession('other')))
    expect(fetch.mock.calls[0]?.[1]?.signal?.aborted).toBe(true)
    pending.resolve(new Blob([body]))
    await expect.element(page.getByRole('button', { name: labels.exportOpen })).toBeVisible()
    expect(create).not.toHaveBeenCalled()
    expect(fetch).toHaveBeenCalledTimes(1)
    await page.getByRole('button', { name: labels.exportOpen }).click()
    await page.getByRole('button', { name: labels.exportCsv, exact: true }).click()
    await expect.element(page.getByRole('status')).toHaveTextContent(labels.exportDone)
    expect(new Headers(fetch.mock.calls[1]?.[1]?.headers).get('x-participant-owner-id')).toBe(
        'other',
    )
    expect(create).toHaveBeenCalledTimes(1)
    expect(click).toHaveBeenCalledTimes(1)
    await vi.waitFor(() => expect(revoke).toHaveBeenCalledWith('blob:current-owner'))
})

it('проверяет владельца после тела CSV, когда cookie сменилась без уведомления storage', async () => {
    sessionStorage.clear()
    const owner = '019b1000-0000-7000-8000-000000000001'
    let currentOwner = owner
    const body = 'e-mail;имя;дата записи;статус записи\r\n'
    const response = new Response(body, {
        headers: {
            'Content-Type': 'text/csv',
            'X-Export-Bytes': '63',
            'Content-Disposition':
                'attachment; filename="participants-12345678-1234-1234-1234-123456789abc.csv"',
        },
    })
    const pending = Promise.withResolvers<Blob>()
    const readBlob = vi.spyOn(response, 'blob').mockReturnValue(pending.promise)
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (url) =>
        url === '/api/participant/session'
            ? Response.json({ user: { id: currentOwner, email: 'account@example.test' } })
            : response,
    )
    const create = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:old-owner')
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
    const { auth } = getMessages('ru')
    await render(
        <ParticipantSessionBoundary
            expectedOwnerUserId={owner}
            labels={auth}
            returnPath="/ru/organizer"
        >
            <ManagementExport
                scope="organizer"
                locale="ru"
                eventId="23"
                status="confirmed"
                onForbidden={forbidden}
            />
        </ParticipantSessionBoundary>,
    )
    await page.getByRole('button', { name: labels.exportOpen }).click()
    await page.getByRole('button', { name: labels.exportCsv, exact: true }).click()
    await vi.waitFor(() => expect(readBlob).toHaveBeenCalledTimes(1))
    currentOwner = '019b1000-0000-7000-8000-000000000002'
    pending.resolve(new Blob([body]))
    await expect.element(page.getByText(auth.sessionChanged)).toBeVisible()
    expect(create).not.toHaveBeenCalled()
})
