'use client'

import type { Locale } from '#/i18n/messages'

import { cn } from '@repo/core/cn'
import { typographyPresetVariants } from '@repo/core/typography/preset-variants'
import Link from 'next/link'
import { Suspense } from 'react'

import { HeaderAccount } from '#/components/eventhub/header-account'
import { HeaderNavLinks } from '#/components/eventhub/header-nav-links'
import { LocaleToggle } from '#/components/eventhub/locale-toggle'
import { ThemeToggle } from '#/components/eventhub/theme-toggle'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { useParticipantSessionController } from '#/modules/participant-session/use-participant-session-controller'
import { headerNavigation, navigation } from '#/navigation/routes'

export function SiteHeader({ locale }: { locale: Locale }) {
    const labels = getMessages(locale).shell
    const session = useParticipantSessionController()
    const navigationLinks = headerNavigation(
        session.state.status === 'authenticated' ? session.state.roles : [],
    )
    const links = navigationLinks.map((link) => ({
        href: link.href,
        label: labels[link.labelKey],
    }))

    return (
        <header className={`
            sticky top-0 z-40 border-b border-border/80 bg-background/90 backdrop-blur-lg
        `}>
            <div className={`
                eventhub-container flex h-16 items-center gap-3
                min-[1121px]:gap-8
                md:h-19 md:gap-4.5
            `}>
                <Link aria-label="EventHub" className={`
                    inline-flex shrink-0 items-center gap-2 font-extrabold
                    min-[381px]:gap-2.75
                `} href={localizedPath(navigation.catalog.href, locale)}>
                    <span aria-hidden="true" className={`
                        relative grid size-8.5 place-items-center rounded-[10px_10px_10px_3px]
                        bg-primary text-lg tracking-[-0.08em] text-primary-foreground
                        after:absolute after:top-[15px] after:-right-1 after:size-2
                        after:rounded-full after:bg-background
                        md:size-9.5 md:rounded-[12px_12px_12px_3px]
                    `}>
                        E/
                    </span>
                    <span className={`
                        text-lg leading-none tracking-[-0.055em]
                        max-[420px]:sr-only
                        md:text-xl
                    `}>
                        Event<span className="text-primary-hover">Hub</span>
                    </span>
                </Link>
                <nav aria-label={labels.navigation} className={`
                    hidden items-center gap-1
                    min-[901px]:flex
                `}>
                    <HeaderNavLinks
                        links={links}
                        locale={locale}
                        className={cn(typographyPresetVariants({ preset: 'label' }), `
                            rounded-full px-3 py-2.5 text-muted-foreground
                            hover:bg-muted hover:text-foreground
                            aria-[current=location]:bg-secondary
                            aria-[current=location]:text-secondary-foreground
                            [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:px-[13px]
                            [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:font-semibold
                        `)}
                    />
                </nav>
                <div className={`
                    ms-auto flex shrink-0 items-center gap-1.5
                    md:gap-2
                `}>
                    <Suspense fallback={<span aria-hidden="true" className="h-9 w-18" />}>
                        <LocaleToggle labels={labels} locale={locale} />
                    </Suspense>
                    <ThemeToggle labels={labels} />
                    <HeaderAccount locale={locale} links={navigationLinks} session={session} />
                </div>
            </div>
        </header>
    )
}
