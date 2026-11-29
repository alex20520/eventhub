import type { ReactNode } from 'react'

import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { ParticipantSessionBoundary } from '#/modules/participant-session/participant-session-boundary'

/** UI session boundary; data and mutations still authorize on the server. */
export default async function PrivateLayout({ children }: { children: ReactNode }) {
    const locale = await getLocale()
    return (
        <div className={`
            eventhub-container py-10
            sm:py-16
        `}>
            <ParticipantSessionBoundary
                labels={getMessages(locale).auth}
                returnPath={localizedPath('/cabinet', locale)}
            >
                {children}
            </ParticipantSessionBoundary>
        </div>
    )
}
