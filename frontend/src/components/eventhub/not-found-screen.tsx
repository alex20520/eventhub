import type { Locale } from '#/i18n/messages'

import { Card } from '@repo/core/card'

import { getMessages } from '#/i18n/messages'

export function NotFoundScreen({ locale }: { locale: Locale }) {
    const { pageNotFound } = getMessages(locale)

    return (
        <div data-eventhub-system-state="404" className={`
                eventhub-container min-h-[70vh] py-6
                md:pt-10 md:pb-20
            `}>
            <Card className={`
                mx-auto my-12 grid max-w-[580px] justify-items-center gap-3 px-7 py-[52px]
                text-center
            `}>
                <div className="font-display text-[100px] leading-none text-primary">404</div>
                <h1 className="font-display text-3xl/tight">{pageNotFound.title}</h1>
                <p className="text-base text-muted-foreground">{pageNotFound.description}</p>
            </Card>
        </div>
    )
}
