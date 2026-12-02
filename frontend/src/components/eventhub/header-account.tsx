'use client'

import type { Locale } from '#/i18n/messages'

import { Menu } from '@repo/core/menu'
import { toast } from '@repo/core/toast'
import { LogOutIcon, UserRoundIcon } from 'lucide-react'
import Link from 'next/link'
import { usePathname } from 'next/navigation'
import { useRef } from 'react'

import { headerIconButtonVariants } from '#/components/eventhub/site-header-variants'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { useParticipantSessionController } from '#/modules/participant-session/use-participant-session-controller'
import { navigation } from '#/navigation/routes'

export function HeaderAccount({ locale }: { locale: Locale }) {
    const labels = getMessages(locale)
    const pathname = usePathname()
    const loginRef = useRef<HTMLAnchorElement>(null)
    const { signOut, state } = useParticipantSessionController()
    const icon = <UserRoundIcon aria-hidden="true" className="size-5" strokeWidth={1.8} />
    const className = headerIconButtonVariants({ variant: 'cabinet' })

    async function handleSignOut() {
        const result = await signOut()

        if (result !== undefined) {
            toast.add({
                title: labels.auth[result],
                type: result === 'signedOut' ? 'success' : 'error',
            })
            requestAnimationFrame(() => loginRef.current?.focus())
        }
    }

    if (state.status === 'loading') {
        return (
            <button
                type="button"
                aria-label={labels.auth.checkingSession}
                className={className}
                disabled
            >
                {icon}
            </button>
        )
    }

    if (state.status !== 'authenticated') {
        return (
            <Link ref={loginRef} className={`
                inline-flex h-9.5 shrink-0 items-center justify-center
                rounded-(--eventhub-radius-pill) border border-border bg-card px-3 text-xs font-bold
                whitespace-nowrap text-foreground
                hover:border-input hover:bg-(--neutral-soft)
                md:h-10.5 md:px-4 md:text-sm
            `} href={localizedPath(navigation.auth.href, locale)} prefetch={false}>
                {labels.shell[navigation.auth.labelKey]}
            </Link>
        )
    }

    return (
        <Menu.Root key={pathname} modal={false}>
            <Menu.Trigger aria-label={labels.shell.accountMenu} className={className}>
                {icon}
            </Menu.Trigger>
            <Menu.Portal>
                <Menu.Positioner align="end" className="z-50" sideOffset={8}>
                    <Menu.Popup aria-label={labels.shell.accountMenu} className={`
                        min-w-40 rounded-md border border-border bg-card p-1 text-card-foreground
                        shadow-md outline-none
                    `}>
                        <Menu.Item
                            className={`
                                flex cursor-pointer items-center gap-2 rounded-sm px-3 py-2 text-sm
                                font-semibold outline-none
                                data-highlighted:bg-muted
                            `}
                            onClick={() => {
                                void handleSignOut()
                            }}
                        >
                            <LogOutIcon aria-hidden="true" className="size-4" />
                            {labels.auth.signOut}
                        </Menu.Item>
                    </Menu.Popup>
                </Menu.Positioner>
            </Menu.Portal>
        </Menu.Root>
    )
}
