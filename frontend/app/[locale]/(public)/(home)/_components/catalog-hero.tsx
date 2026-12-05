import type { EventCatalogItem } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { TypographyPreset } from '@repo/core/typography'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { formatDate } from '#/utils/date'

export function CatalogHero({ event, locale }: { event?: EventCatalogItem; locale: Locale }) {
    const labels = getMessages(locale).catalog
    return (
        <section className={`
            relative overflow-hidden pt-8.5 pb-6.5
            before:pointer-events-none before:absolute before:inset-0
            before:bg-[linear-gradient(var(--line)_1px,transparent_1px),linear-gradient(90deg,var(--line)_1px,transparent_1px)]
            before:mask-[linear-gradient(to_right,transparent,black_55%,black)]
            before:bg-size-[48px_48px] before:opacity-38
            md:pt-14.5 md:pb-11
        `}>
            <div className={`
                relative eventhub-container grid items-center gap-16
                md:grid-cols-[minmax(0,1.2fr)_minmax(250px,.8fr)] md:gap-9
                min-[56.3125rem]:grid-cols-[minmax(0,1.55fr)_minmax(300px,.65fr)]
                min-[56.3125rem]:gap-16
            `}>
                <div>
                    <TypographyPreset as="p" preset="label" className={`
                        mb-3 flex items-center gap-2 tracking-widest text-muted-foreground uppercase
                        before:h-px before:w-5.5 before:bg-primary before:content-['']
                    `}>
                        {labels.eyebrow}
                    </TypographyPreset>
                    <h1 className={`
                        mb-5.5 max-w-195 font-display text-hero-mobile leading-[1.08]
                        tracking-[-.045em]
                        md:text-display
                    `}>
                        {labels.meet}
                        <br />
                        <span className={`
                            relative whitespace-nowrap text-primary
                            after:absolute after:inset-x-0 after:-bottom-0.5 after:h-1.75
                            after:-rotate-1 after:rounded-[50%] after:bg-primary after:opacity-80
                            after:content-['']
                        `}>{labels.share}</span>
                        <br />
                        {labels.create}
                    </h1>
                    <TypographyPreset
                        as="p"
                        preset="body"
                        className="max-w-147.5 text-muted-foreground"
                    >
                        {labels.intro}
                    </TypographyPreset>
                </div>
                {event ? (
                    <Link
                        href={localizedPath(
                            `/events/${encodeURIComponent(event.sourceId)}`,
                            locale,
                        )}
                        className={`
                            relative hidden min-h-70 rotate-2 overflow-hidden
                            rounded-[4px_36px_4px_36px] bg-(--poster-lime) p-7
                            text-(--eventhub-hero-surface)
                            shadow-[12px_14px_0_var(--eventhub-hero-surface)]
                            before:absolute before:-top-21.25 before:-right-36.25 before:size-57.5
                            before:rounded-full before:border-42 before:border-current
                            before:content-['']
                            after:absolute after:right-9.5 after:-bottom-13 after:size-25
                            after:rounded-full after:bg-primary after:content-['']
                            md:block
                        `}
                    >
                        <p className="relative z-1 mb-17.5 text-xs font-extrabold tracking-[.16em]">
                            EVENTHUB
                        </p>
                        <TypographyPreset as="p" preset="label" className="relative z-1 mb-2.5">
                            {formatDate(new Date(event.startsAt), locale, event.timezone)}
                        </TypographyPreset>
                        <TypographyPreset
                            as="h2"
                            preset="section-title"
                            className="relative z-1 max-w-57.5 wrap-anywhere"
                        >
                            {event.title}
                        </TypographyPreset>
                    </Link>
                ) : null}
            </div>
        </section>
    )
}
