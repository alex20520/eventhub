import type { Metadata } from 'next'

import { listEvents } from '@repo/api'
import { buttonVariants } from '@repo/core/button'
import { Card, CardContent } from '@repo/core/card'
import { NumberedPagination } from '@repo/core/pagination'
import { TypographyPreset } from '@repo/core/typography'
import Link from 'next/link'
import { connection } from 'next/server'

import { clientEnvironment } from '#/env/client'
import { serverEnvironment } from '#/env/server'
import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { navigation } from '#/navigation/routes'
import { CatalogHero } from '@/[locale]/(public)/(home)/_components/catalog-hero'
import {
    catalogHref,
    catalogValues,
    normalizeCatalogSearch,
} from '@/[locale]/(public)/(home)/_components/catalog-query'
import { CatalogToolbar } from '@/[locale]/(public)/(home)/_components/catalog-toolbar'
import { EventCard } from '@/[locale]/(public)/(home)/_components/event-card'

export const instant = false

export async function generateMetadata({ searchParams }: CatalogPageProps): Promise<Metadata> {
    const locale = await getLocale()
    const labels = getMessages(locale)
    const search = normalizeCatalogSearch(await searchParams)
    const base = clientEnvironment.NEXT_PUBLIC_FRONT_URL
    const url = new URL(
        catalogHref(
            localizedPath(navigation.catalog.href, locale),
            {
                page: search.page === '1' ? undefined : search.page,
                page_size: search.page_size === '20' ? undefined : search.page_size,
            },
            catalogValues(search),
            false,
        ),
        base,
    ).href
    const title = `${labels.shell.catalog} · EventHub`
    const description = labels.metadata.catalogDescription
    const image = new URL('/api/catalog-preview', base).href
    return {
        alternates: { canonical: url },
        description,
        openGraph: {
            title,
            description,
            url,
            siteName: 'EventHub',
            locale: locale === 'ru' ? 'ru_RU' : 'en_US',
            type: 'website',
            images: [{ url: image, width: 1200, height: 630, alt: 'EventHub' }],
        },
        robots: { index: true },
        title,
        twitter: { card: 'summary_large_image', title, description, images: [image] },
    }
}

interface CatalogPageProps {
    searchParams: Promise<Record<string, string | string[] | undefined>>
}

export default async function CatalogPage({ searchParams }: CatalogPageProps) {
    await connection()
    const locale = await getLocale()
    const labels = getMessages(locale)
    const search = normalizeCatalogSearch(await searchParams)
    const result = await listEvents({
        path: { locale },
        query: {
            query: typeof search.query === 'string' ? search.query : undefined,
            city: typeof search.city === 'string' ? search.city : undefined,
            topic: typeof search.topic === 'string' ? search.topic : undefined,
            date_from: typeof search.date_from === 'string' ? search.date_from : undefined,
            date_to: typeof search.date_to === 'string' ? search.date_to : undefined,
            available_only: search.available_only === 'true' ? true : undefined,
            page: typeof search.page === 'string' ? Number(search.page) : undefined,
            page_size: typeof search.page_size === 'string' ? Number(search.page_size) : undefined,
        },
        baseUrl: serverEnvironment.BACK_INTERNAL_URL,
        cache: 'no-store',
        signal: AbortSignal.timeout(10_000),
    })
    const pagination = result.data?.pagination
    const pages = pagination ? Math.ceil(pagination.totalItems / pagination.pageSize) : 0
    const pageHref = (page: number) =>
        catalogHref(
            localizedPath('/', locale),
            { ...search, page: String(page) },
            catalogValues(search),
            false,
        )
    return (
        <div className="flex-1">
            <CatalogHero event={result.data?.items[0]} locale={locale} />
            <div className="eventhub-container pb-20">
                <CatalogToolbar
                    filters={result.data?.filters ?? { cities: [], topics: [] }}
                    locale={locale}
                    search={search}
                    totalItems={result.data?.pagination.totalItems ?? 0}
                />
                {result.data ? (
                    result.data.items.length > 0 ? (
                        <ul className={`
                            grid gap-4
                            md:grid-cols-2 md:gap-6
                            min-[70.0625rem]:grid-cols-3
                        `}>
                            {result.data.items.map((event) => (
                                <li key={event.sourceId} data-event-id={event.sourceId}>
                                    <EventCard event={event} locale={locale} />
                                </li>
                            ))}
                        </ul>
                    ) : (
                        <Card className="mx-auto mt-12 max-w-145 text-center">
                            <CardContent className="grid justify-items-center">
                                <div aria-hidden="true" className={`
                                    relative h-25 w-29
                                    before:absolute before:inset-[8px_20px_12px_0] before:-rotate-8
                                    before:rounded-md before:border-2 before:border-foreground
                                    before:bg-(--poster-lime) before:content-['']
                                    after:absolute after:inset-[0_0_0_30px] after:rounded-full
                                    after:border-2 after:border-foreground after:bg-accent
                                    after:content-['']
                                `} />
                                <TypographyPreset as="h2" preset="section-title" role="status">
                                    {labels.catalog.empty}
                                </TypographyPreset>
                                <TypographyPreset
                                    as="p"
                                    preset="body"
                                    className="max-w-[44ch] text-muted-foreground"
                                >
                                    {labels.catalog.emptyHint}
                                </TypographyPreset>
                                <Link
                                    className={buttonVariants()}
                                    href={localizedPath(navigation.catalog.href, locale)}
                                >
                                    {labels.catalog.reset}
                                </Link>
                            </CardContent>
                        </Card>
                    )
                ) : (
                    <TypographyPreset as="p" preset="body" role="alert">
                        {labels.catalog.error}
                    </TypographyPreset>
                )}
                {pagination && (
                    <NumberedPagination
                        page={pagination.page}
                        totalPages={pages}
                        hrefForPage={pageHref}
                        label={labels.cabinet.pagination}
                        previousLabel={labels.cabinet.previousPage}
                        nextLabel={labels.cabinet.nextPage}
                        pageLabel={(page) =>
                            labels.cabinet.pagePosition
                                .replace('{page}', String(page))
                                .replace('{pages}', String(pages))
                        }
                        prefetch={false}
                    />
                )}
                {(result.data?.items.length ?? 0) > 0 ? (
                    <Link
                        className={buttonVariants({ variant: 'outline', className: 'mt-6' })}
                        href={localizedPath(navigation.catalog.href, locale)}
                    >
                        {labels.catalog.reset}
                    </Link>
                ) : null}
            </div>
        </div>
    )
}
