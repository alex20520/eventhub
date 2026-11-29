import type { Locale } from '#/i18n/messages'

import { cn } from '@repo/core/cn'
import { MenuIcon, UserRoundIcon } from 'lucide-react'
import Link from 'next/link'
import { Suspense } from 'react'

import { LocaleToggle } from '#/components/eventhub/locale-toggle'
import { headerIconButtonVariants } from '#/components/eventhub/site-header-variants'
import { ThemeToggle } from '#/components/eventhub/theme-toggle'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'

export function SiteHeader({ locale }: { locale: Locale }) {
    const labels = getMessages(locale).shell
    const links = [
        { href: '/', label: labels.catalog },
        { href: '/cabinet', label: labels.myEvents },
    ] as const

    return (
        <header className={`
            sticky top-0 z-40 border-b border-border/80 bg-background/90 backdrop-blur-lg
        `}>
            <div className={`
                eventhub-container flex h-16 items-center gap-3
                min-[1121px]:gap-8
                md:h-19 md:gap-[18px]
            `}>
                <Link className={`
                    inline-flex shrink-0 items-center gap-2 font-extrabold
                    min-[381px]:gap-2.75
                `} href={localizedPath('/', locale)}>
                    <span aria-hidden="true" className={`
                        relative grid size-8.5 place-items-center rounded-[10px_10px_10px_3px]
                        bg-primary text-[19px] tracking-[-0.08em] text-primary-foreground
                        after:absolute after:top-[15px] after:-right-1 after:size-2
                        after:rounded-full after:bg-background
                        md:size-9.5 md:rounded-[12px_12px_12px_3px]
                    `}>
                        E/
                    </span>
                    <span className={`
                        text-[17px] leading-none tracking-[-0.055em]
                        min-[381px]:text-[18px]
                        md:text-[20px]
                    `}>
                        Event<span className="text-primary-hover">Hub</span>
                    </span>
                </Link>
                <nav aria-label={labels.navigation} className={`
                    hidden items-center gap-1
                    min-[901px]:flex
                `}>
                    {links.map(({ href, label }) => (
                        <Link
                            key={href}
                            aria-current={href === '/' ? 'location' : undefined}
                            className={`
                                rounded-full px-[13px] py-2.5 text-sm font-semibold
                                text-muted-foreground
                                hover:bg-muted hover:text-foreground
                                aria-[current=location]:bg-secondary
                                aria-[current=location]:text-secondary-foreground
                            `}
                            href={localizedPath(href, locale)}
                        >
                            {label}
                        </Link>
                    ))}
                </nav>
                <div className={`
                    ms-auto flex items-center gap-1.5
                    md:gap-2
                `}>
                    <Suspense fallback={<span aria-hidden="true" className="h-9 w-18" />}>
                        <LocaleToggle labels={labels} locale={locale} />
                    </Suspense>
                    <ThemeToggle labels={labels} />
                    <Link
                        aria-label={labels.openCabinet}
                        className={headerIconButtonVariants({ variant: 'cabinet' })}
                        href={localizedPath('/cabinet', locale)}
                    >
                        <UserRoundIcon aria-hidden="true" className="size-5" strokeWidth={1.8} />
                    </Link>
                    <details className={`
                        relative
                        min-[901px]:hidden
                    `}>
                        <summary
                            aria-label={labels.menu}
                            className={cn(headerIconButtonVariants(), `
                            list-none
                            [&::-webkit-details-marker]:hidden
                        `)}
                        >
                            <MenuIcon aria-hidden="true" className="size-5" strokeWidth={1.8} />
                        </summary>
                        <nav aria-label={labels.navigation} className={`
                            absolute top-full right-0 mt-2 flex w-max flex-col gap-1 rounded-md
                            border border-border bg-card p-1 shadow-md
                        `}>
                            {links.map(({ href, label }) => (
                                <Link key={href} className={`
                                    rounded-sm px-3 py-2 text-sm font-semibold
                                    hover:bg-muted
                                `} href={localizedPath(href, locale)}>
                                    {label}
                                </Link>
                            ))}
                        </nav>
                    </details>
                </div>
            </div>
        </header>
    )
}
