'use client'

import type { Locale, Messages } from '#/i18n/messages'

import { cn } from '@repo/core/cn'
import { typographyPresetVariants } from '@repo/core/typography/preset-variants'
import { usePathname, useSearchParams } from 'next/navigation'
import { useTransition } from 'react'

import { setLocale } from '#/i18n/actions'
import { locales } from '#/i18n/messages'

export function LocaleToggle({ labels, locale }: { labels: Messages['shell']; locale: Locale }) {
    const pathname = usePathname()
    const search = useSearchParams().toString()
    const returnTo = `${pathname}${search ? `?${search}` : ''}`
    const [isPending, startTransition] = useTransition()

    return (
        <div aria-label={labels.language} aria-busy={isPending} className={`
            flex gap-0.5 rounded-(--eventhub-radius-pill) border border-border bg-card p-0.75
        `} role="group">
            {locales.map((language) => (
                <form
                    key={language}
                    action={setLocale.bind(null, language, returnTo)}
                    onSubmit={(event) => {
                        event.preventDefault()
                        startTransition(async () => {
                            await setLocale(language, returnTo)
                        })
                    }}
                >
                    <button
                        aria-label={language === 'ru' ? 'RU, Русский' : 'EN, English'}
                        aria-pressed={locale === language}
                        disabled={isPending}
                        className={cn(typographyPresetVariants({ preset: 'label' }), `
                            grid min-h-7.5 min-w-7.75 cursor-pointer place-items-center
                            rounded-(--eventhub-radius-pill) border-0 px-1.5 py-1
                            aria-pressed:bg-secondary aria-pressed:text-secondary-foreground
                            aria-[pressed=false]:hover:bg-(--neutral-soft)
                            md:min-h-8 md:min-w-8.5 md:px-2
                            [@media(width<=380px)]:min-w-7
                            [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:text-xs/4
                            [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:font-extrabold
                        `)}
                        lang={language}
                        type="submit"
                    >
                        {language.toUpperCase()}
                    </button>
                </form>
            ))}
        </div>
    )
}
