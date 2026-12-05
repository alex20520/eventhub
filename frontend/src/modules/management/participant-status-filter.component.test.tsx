import { useState } from 'react'
import { afterEach, expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'
import { page, userEvent } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { participantHref } from '#/modules/management/participant-query'
import { ParticipantStatusFilter } from '#/modules/management/participant-status-filter'

const previousTheme = document.documentElement.getAttribute('data-theme')

afterEach(() => {
    if (previousTheme === null) {
        document.documentElement.removeAttribute('data-theme')
    } else {
        document.documentElement.setAttribute('data-theme', previousTheme)
    }
})

const presentations = (['organizer', 'admin'] as const).flatMap((scope) =>
    (['ru', 'en'] as const).flatMap((locale) =>
        (['light', 'dark'] as const).map((theme) => ({ scope, locale, theme })),
    ),
)

it.each(presentations)(
    'выбирает несколько, удаляет чипы и выбирает all без кнопки сброса: $scope $locale $theme',
    async ({ locale, scope, theme }) => {
        document.documentElement.setAttribute('data-theme', theme)
        const labels = getMessages(locale).management
        let setStatus: (value: string) => void
        const push = vi
            .spyOn(globalThis.history, 'pushState')
            .mockImplementation((_state, _unused, url) => {
                setStatus(
                    new URL(String(url), globalThis.location.origin).searchParams.get('status') ??
                        'confirmed',
                )
            })

        function View() {
            const [status, update] = useState('confirmed')
            setStatus = update
            return (
                <main data-theme={theme}>
                    <ParticipantStatusFilter {...{ scope, locale, status }} eventId="23" />
                </main>
            )
        }

        await render(<View />)
        const input = page.getByRole('combobox', { name: labels.statusLabel })
        input.element().focus()
        await userEvent.keyboard('{ArrowDown}')
        await expect.element(input).toHaveAttribute('aria-expanded', 'true')
        await userEvent.keyboard('{ArrowDown}{ArrowDown}{ArrowDown}')
        await userEvent.keyboard('{Enter}')
        expect(push).toHaveBeenLastCalledWith(
            null,
            '',
            participantHref(scope, locale, '23', 1, 'confirmed,cancelled'),
        )
        await expect
            .element(page.getByRole('button', { name: labels.reset, exact: true }))
            .not.toBeInTheDocument()
        await expect
            .element(page.getByRole('option', { name: labels.statuses.confirmed, exact: true }))
            .toHaveAttribute('aria-selected', 'true')
        await expect
            .element(page.getByRole('option', { name: labels.statuses.cancelled, exact: true }))
            .toHaveAttribute('aria-selected', 'true')
        await userEvent.keyboard('{Escape}')
        await expect.element(input).toHaveFocus()
        await page
            .getByRole('button', {
                name: labels.removeStatus.replace('{status}', labels.statuses.confirmed),
            })
            .click()
        expect(push).toHaveBeenLastCalledWith(
            null,
            '',
            participantHref(scope, locale, '23', 1, 'cancelled'),
        )
        await page
            .getByRole('button', {
                name: labels.removeStatus.replace('{status}', labels.statuses.cancelled),
            })
            .click()
        expect(push).toHaveBeenLastCalledWith(
            null,
            '',
            participantHref(scope, locale, '23', 1, 'all'),
        )
        await expect.element(input).toHaveAttribute('placeholder', labels.all)
        await input.click()
        await page.getByRole('option', { name: labels.statuses.expired, exact: true }).click()
        expect(push).toHaveBeenLastCalledWith(
            null,
            '',
            participantHref(scope, locale, '23', 1, 'expired'),
        )
        await page.getByRole('option', { name: labels.all, exact: true }).click()
        expect(push).toHaveBeenLastCalledWith(
            null,
            '',
            participantHref(scope, locale, '23', 1, 'all'),
        )
        await expect
            .element(page.getByRole('option', { name: labels.all, exact: true }))
            .toHaveAttribute('aria-selected', 'true')
        await userEvent.keyboard('{Escape}')
        await expect
            .element(page.getByRole('button', { name: labels.reset, exact: true }))
            .not.toBeInTheDocument()
        await input.click()
        await userEvent.keyboard('zzzz')
        await expect.element(page.getByText(labels.noStatuses, { exact: true })).toBeVisible()
        await userEvent.keyboard('{Control>}a{/Control}{Backspace}')
        await page
            .getByRole('option', { name: labels.statuses.pending_payment, exact: true })
            .click()
        await page.getByRole('option', { name: labels.statuses.expired, exact: true }).click()
        await page.getByRole('option', { name: labels.statuses.cancelled, exact: true }).click()

        try {
            for (const width of [320, 390, 768, 1440, 1920]) {
                await page.viewport(width, 900)
                await expect
                    .poll(() => document.documentElement.scrollWidth)
                    .toBeLessThanOrEqual(window.innerWidth)
                const popup = page.getByRole('listbox').element().getBoundingClientRect()
                expect(popup.left).toBeGreaterThanOrEqual(0)
                expect(popup.right).toBeLessThanOrEqual(window.innerWidth)
                const label = document.querySelector('label')!
                expect(getComputedStyle(label).fontSize).toBe('14px')
                expect(getComputedStyle(label).lineHeight).toBe('20px')
                expect(getComputedStyle(label).fontWeight).toBe('700')

                for (const element of document.querySelectorAll(
                    '[data-slot="combobox-chip"], [role="option"]',
                )) {
                    expect(getComputedStyle(element).fontSize).toBe('14px')
                    expect(getComputedStyle(element).lineHeight).toBe('20px')
                }

                expect(getComputedStyle(input.element()).fontSize).toBe(
                    width < 768 ? '16px' : '14px',
                )
            }
        } finally {
            await page.viewport(1280, 720)
        }
    },
)
