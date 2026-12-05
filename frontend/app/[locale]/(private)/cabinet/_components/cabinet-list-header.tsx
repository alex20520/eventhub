import type { Locale } from '#/i18n/messages'
import type { CabinetEvents } from '#/modules/cabinet/list'

import { TypographyPreset } from '@repo/core/typography'
import { UserRoundIcon } from 'lucide-react'

import { getMessages } from '#/i18n/messages'

export function CabinetListHeader({
    locale,
    profile,
}: {
    locale: Locale
    profile?: CabinetEvents['profile']
}) {
    const labels = getMessages(locale).cabinet
    const initials = profile?.name
        ?.trim()
        .split(/\s+/)
        .slice(0, 2)
        .map((part) => part[0])
        .join('')
        .toUpperCase()

    return (
        <header className={`
            mb-1 flex min-w-0 items-center gap-4
            sm:-mt-6
        `}>
            <div aria-hidden="true" className={`
                grid size-[58px] shrink-0 place-items-center rounded-[50%_50%_50%_16px]
                bg-(--poster-lime) text-(--eventhub-hero-surface)
            `}>
                {initials !== undefined && initials !== '' ? (
                    initials
                ) : (
                    <UserRoundIcon className="size-6" strokeWidth={1.6} />
                )}
            </div>
            <div className="min-w-0">
                <TypographyPreset as="p" preset="label" className={`
                    flex items-center gap-2 tracking-widest text-muted-foreground uppercase
                    before:h-px before:w-5 before:bg-primary
                `}>
                    {labels.eyebrow}
                </TypographyPreset>
                <TypographyPreset as="h1" preset="page-title" className="mb-1 wrap-anywhere">
                    {labels.title}
                </TypographyPreset>
                {profile ? (
                    <TypographyPreset
                        as="p"
                        preset="body"
                        className="max-w-[65ch] wrap-anywhere text-muted-foreground"
                    >
                        {profile.name !== null && profile.name !== '' ? `${profile.name} · ` : ''}
                        {profile.email}
                    </TypographyPreset>
                ) : null}
            </div>
        </header>
    )
}
