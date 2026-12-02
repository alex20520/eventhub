import type { Locale } from '#/i18n/messages'

import { UserRoundIcon } from 'lucide-react'

import { getMessages } from '#/i18n/messages'

export function CabinetListHeader({ locale }: { locale: Locale }) {
    const labels = getMessages(locale).cabinet

    return (
        <header className="flex min-w-0 items-center gap-4">
            <div aria-hidden="true" className={`
                grid size-14 shrink-0 place-items-center rounded-lg bg-(--poster-lime)
                text-(--eventhub-hero-surface)
            `}>
                <UserRoundIcon className="size-6" strokeWidth={1.6} />
            </div>
            <div className="grid min-w-0 gap-2">
                <p className={`
                    flex items-center gap-2 text-xs font-extrabold tracking-widest
                    text-muted-foreground uppercase
                    before:h-px before:w-5 before:bg-primary
                `}>{labels.eyebrow}</p>
                <h1 className="font-display text-3xl/tight tracking-tight wrap-anywhere">
                    {labels.title}
                </h1>
                <p className="max-w-[65ch] text-sm text-muted-foreground">{labels.intro}</p>
            </div>
        </header>
    )
}
