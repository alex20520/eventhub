import type { Metadata } from 'next'

import { listEvents } from '@repo/api'
import { Button, buttonVariants } from '@repo/core/button'
import { Card } from '@repo/core/card'
import { Input } from '@repo/core/input'
import { SearchIcon } from 'lucide-react'
import Link from 'next/link'
import { Suspense } from 'react'

import { SiteFooter } from '#/components/eventhub/site-footer'
import { SiteHeader } from '#/components/eventhub/site-header'
import { serverEnvironment } from '#/env/server'
import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { CatalogHero } from '@/affiche/_components/catalog-hero'
import { EventCard } from '@/affiche/_components/event-card'

export const instant = false

export async function generateMetadata(): Promise<Metadata> {
    const labels = getMessages(await getLocale())
    return {
        description: labels.metadata.afficheDescription,
        robots: { index: false },
        title: `${labels.shell.affiche} · EventHub`,
    }
}

interface AffichePageProps {
    searchParams: Promise<Record<string, string | string[] | undefined>>
}

export default function AffichePage(props: AffichePageProps) {
    return (
        <Suspense>
            <LocalizedAffichePage {...props} />
        </Suspense>
    )
}

async function LocalizedAffichePage({ searchParams }: AffichePageProps) {
    const locale = await getLocale()
    const labels = getMessages(locale)
    const search = await searchParams
    const result = await listEvents({
        query: { locale, query: typeof search.query === 'string' ? search.query : undefined },
        baseUrl: serverEnvironment.BACK_INTERNAL_URL,
        cache: 'no-store',
        signal: AbortSignal.timeout(10_000),
    })
    return (
        <>
            <SiteHeader locale={locale} />
            <main>
                <CatalogHero event={result.data?.items[0]} locale={locale} />
                <div className="eventhub-container pb-20">
                    <form
                        action={localizedPath('/affiche', locale)}
                        method="get"
                        role="search"
                        className={`
                            relative z-2 mb-8 flex items-center gap-2.5 rounded-md border
                            border-border bg-card p-3
                            md:rounded-lg md:p-4.5 md:shadow-sm
                        `}
                    >
                        <label className="relative flex-1" htmlFor="catalog-search">
                            <span className="sr-only">{labels.catalog.search}</span>
                            <SearchIcon aria-hidden="true" className={`
                                pointer-events-none absolute top-4 left-4 z-1 size-4.5
                                text-muted-foreground
                            `} />
                            <Input
                                className="pl-11"
                                id="catalog-search"
                                name="query"
                                type="search"
                                placeholder={labels.catalog.searchPlaceholder}
                                defaultValue={typeof search.query === 'string' ? search.query : ''}
                            />
                        </label>
                        <Button type="submit">{labels.catalog.search}</Button>
                    </form>
                    <p className="mb-5 text-right text-sm text-muted-foreground">
                        {labels.catalog.found}: {result.data?.pagination.totalItems ?? 0}
                    </p>
                    {result.data ? (
                        result.data.items.length > 0 ? (
                            <ul className={`
                                grid gap-4
                                md:grid-cols-2 md:gap-5.5
                                min-[70.0625rem]:grid-cols-3
                            `}>
                                {result.data.items.map((event, index) => (
                                    <li key={event.sourceId} data-event-id={event.sourceId}>
                                        <EventCard event={event} index={index} locale={locale} />
                                    </li>
                                ))}
                            </ul>
                        ) : (
                            <Card className={`
                                mx-auto my-12 grid max-w-145 justify-items-center px-7 py-13
                                text-center
                            `}>
                                <div aria-hidden="true" className={`
                                    relative mb-6 h-25 w-29
                                    before:absolute before:inset-[8px_20px_12px_0] before:-rotate-8
                                    before:rounded-md before:border-2 before:border-foreground
                                    before:bg-(--poster-lime) before:content-['']
                                    after:absolute after:inset-[0_0_0_30px] after:rounded-full
                                    after:border-2 after:border-foreground after:bg-accent
                                    after:content-['']
                                `} />
                                <h2 className="font-display text-2xl" role="status">
                                    {labels.catalog.empty}
                                </h2>
                                <p className="max-w-[44ch] text-muted-foreground">
                                    {labels.catalog.emptyHint}
                                </p>
                                <Link
                                    className={buttonVariants()}
                                    href={localizedPath('/affiche', locale)}
                                >
                                    {labels.catalog.reset}
                                </Link>
                            </Card>
                        )
                    ) : (
                        <p role="alert">{labels.catalog.error}</p>
                    )}
                    {(result.data?.items.length ?? 0) > 0 ? (
                        <Link
                            className={buttonVariants({ variant: 'outline', className: 'mt-6' })}
                            href={localizedPath('/affiche', locale)}
                        >
                            {labels.catalog.reset}
                        </Link>
                    ) : null}
                </div>
            </main>
            <SiteFooter locale={locale} />
        </>
    )
}
