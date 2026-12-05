import type { Locale } from '#/i18n/messages'

import { Card } from '@repo/core/card'

import { serviceErrorTitle } from '#/i18n/service-error'

export function ServiceErrorScreen({ locale }: { locale: Locale }) {
    return (
        <div data-eventhub-system-state="500" className={`
            eventhub-container py-6
            md:pt-10 md:pb-20
        `}>
            <Card className={`
                mx-auto my-12 grid max-w-[580px] justify-items-center gap-0 px-7 py-[52px]
                text-center
            `}>
                <div className="font-display text-[100px] leading-none text-primary">500</div>
                <h1 className="font-display text-3xl/tight">{serviceErrorTitle[locale]}</h1>
            </Card>
        </div>
    )
}
