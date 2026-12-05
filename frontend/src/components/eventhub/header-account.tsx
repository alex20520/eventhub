'use client'

import type { Locale } from '#/i18n/messages'
import type { useParticipantSessionController } from '#/modules/participant-session/use-participant-session-controller'
import type { NavigationLink } from '#/navigation/routes'

import { Menu } from '@repo/core/menu'
import { LogOutIcon, UserRoundIcon } from 'lucide-react'
import Link from 'next/link'
import { usePathname } from 'next/navigation'
import { useRef } from 'react'

import { headerIconButtonVariants } from '#/components/eventhub/site-header-variants'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { activeNavHref, navigation } from '#/navigation/routes'

export function HeaderAccount({
    links,
    locale,
    session,
}: {
    links: readonly NavigationLink[]
    locale: Locale
    session: Pick<ReturnType<typeof useParticipantSessionController>, 'signOut' | 'state'>
}) {
    const labels = getMessages(locale)
    const pathname = usePathname()
    const loginRef = useRef<HTMLAnchorElement>(null)
    const { signOut, state } = session
    const icon = <UserRoundIcon aria-hidden="true" className="size-5" strokeWidth={1.8} />
    const authenticated = state.status === 'authenticated'
    const loading = state.status === 'loading'
    const triggerRef = useRef<HTMLButtonElement>(null)
    const active = activeNavHref(pathname?.replace(/^\/(en|ru)(?=\/|$)/, '') || '/', links)
    const className = headerIconButtonVariants({ variant: 'cabinet' })

    async function handleSignOut() {
        const result = await signOut()

        if (result !== undefined) {
            requestAnimationFrame(() => {
                const login = loginRef.current

                if (login && login.getClientRects().length > 0) {
                    login.focus()
                } else {
                    triggerRef.current?.focus()
                }
            })
        }
    }

    return (
        <>
            {loading && (
                <button type="button" aria-label={labels.auth.checkingSession} className={`
                    ${className}
                    max-[900px]:hidden
                `} disabled>
                    {icon}
                </button>
            )}
            {!loading && !authenticated && (
                <Link ref={loginRef} className={`
                    hidden h-9.5 shrink-0 items-center justify-center
                    rounded-(--eventhub-radius-pill) border border-border bg-card px-3 text-xs
                    font-bold whitespace-nowrap text-foreground
                    hover:border-input hover:bg-(--neutral-soft)
                    min-[901px]:inline-flex
                    md:h-10.5 md:px-4 md:text-sm
                `} href={localizedPath(navigation.auth.href, locale)} prefetch={false}>
                    {labels.shell[navigation.auth.labelKey]}
                </Link>
            )}
            <Menu.Root key={pathname} modal={false}>
                <Menu.Trigger
                    ref={triggerRef}
                    aria-label={authenticated ? labels.shell.accountMenu : labels.shell.menu}
                    className={authenticated ? className : `
                        ${className}
                        min-[901px]:hidden
                    `}
                >
                    {icon}
                </Menu.Trigger>
                <Menu.Portal>
                    <Menu.Positioner align="end" className="z-50" sideOffset={8}>
                        <Menu.Popup aria-label={labels.shell.accountMenu} className={`
                            min-w-40 rounded-md border border-border bg-card p-1
                            text-card-foreground shadow-md outline-none
                        `}>
                            {links.map(({ href, labelKey }) => (
                                <Menu.LinkItem
                                    key={href}
                                    render={
                                        <Link href={localizedPath(href, locale)} prefetch={false} />
                                    }
                                    aria-current={active === href ? 'location' : undefined}
                                    className={`
                                        block rounded-sm px-3 py-2 text-sm font-semibold
                                        outline-none
                                        aria-[current=location]:bg-secondary
                                        aria-[current=location]:text-secondary-foreground
                                        data-highlighted:bg-muted
                                        min-[901px]:hidden
                                    `}
                                    closeOnClick
                                >
                                    {labels.shell[labelKey]}
                                </Menu.LinkItem>
                            ))}
                            {!loading && !authenticated && (
                                <Menu.LinkItem
                                    render={
                                        <Link
                                            href={localizedPath(navigation.auth.href, locale)}
                                            prefetch={false}
                                        />
                                    }
                                    className={`
                                        block rounded-sm px-3 py-2 text-sm font-semibold
                                        outline-none
                                        data-highlighted:bg-muted
                                    `}
                                    closeOnClick
                                >
                                    {labels.shell.signIn}
                                </Menu.LinkItem>
                            )}
                            {authenticated && (
                                <Menu.Item
                                    className={`
                                        flex cursor-pointer items-center gap-2 rounded-sm px-3 py-2
                                        text-sm font-semibold outline-none
                                        data-highlighted:bg-muted
                                    `}
                                    onClick={() => {
                                        void handleSignOut()
                                    }}
                                >
                                    <LogOutIcon aria-hidden="true" className="size-4" />
                                    {labels.auth.signOut}
                                </Menu.Item>
                            )}
                        </Menu.Popup>
                    </Menu.Positioner>
                </Menu.Portal>
            </Menu.Root>
        </>
    )
}
