import type { Locale } from '#/i18n/messages'

import { cn } from '@repo/core/cn'
import { typographyPresetVariants } from '@repo/core/typography/preset-variants'

import { getMessages } from '#/i18n/messages'

const currentYear = new Date().getFullYear()

export function SiteFooter({ locale }: { locale: Locale }) {
    return (
        <footer className={cn(typographyPresetVariants({ preset: 'body' }), `
            border-t border-border py-6 text-muted-foreground
            md:py-8
            max-md:[body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:pt-8
            max-md:[body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:pb-22
        `)}>
            <div className="eventhub-container">
                © {getMessages(locale).metadata.siteDescription} {currentYear}
            </div>
        </footer>
    )
}
