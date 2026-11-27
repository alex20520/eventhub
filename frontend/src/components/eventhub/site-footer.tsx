import type { Locale } from '#/i18n/messages'

import { getMessages } from '#/i18n/messages'

const currentYear = new Date().getFullYear()

export function SiteFooter({ locale }: { locale: Locale }) {
    return (
        <footer className={`
            border-t border-border pt-8 pb-22 text-sm text-muted-foreground
            md:pb-8
        `}>
            <div className="eventhub-container">
                © {getMessages(locale).metadata.siteDescription} {currentYear}
            </div>
        </footer>
    )
}
