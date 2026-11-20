import type { Locale, Messages } from '#/i18n/messages'

import { setLocale } from '#/i18n/actions'
import { locales } from '#/i18n/messages'

export function LocaleToggle({ labels, locale }: { labels: Messages['shell']; locale: Locale }) {
    return (
        <div aria-label={labels.language} className={`
            flex gap-0.5 rounded-(--eventhub-radius-pill) border border-border bg-card p-0.75
        `} role="group">
            {locales.map((language) => (
                <form key={language} action={setLocale.bind(null, language)}>
                    <button
                        aria-label={language === 'ru' ? 'RU, Русский' : 'EN, English'}
                        aria-pressed={locale === language}
                        className={`
                            grid min-h-7.5 min-w-7.75 cursor-pointer place-items-center
                            rounded-(--eventhub-radius-pill) border-0 px-1.5 py-1 text-[11px]
                            font-extrabold
                            aria-pressed:bg-secondary aria-pressed:text-secondary-foreground
                            aria-[pressed=false]:hover:bg-(--neutral-soft)
                            md:min-h-8 md:min-w-8.5 md:px-2
                            [@media(width<=380px)]:min-w-7
                        `}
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
