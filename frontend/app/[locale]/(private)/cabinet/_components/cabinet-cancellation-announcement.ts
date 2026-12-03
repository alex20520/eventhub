import type { Locale } from '#/i18n/messages'
import type { useCabinetCancellation } from '@/[locale]/(private)/cabinet/_components/use-cabinet-cancellation'

import { getMessages } from '#/i18n/messages'

export function cancellationAnnouncement(
    status: ReturnType<typeof useCabinetCancellation>['state']['status'],
    locale: Locale,
) {
    const text = getMessages(locale).cabinet.cancellationResult

    return {
        idle: '',
        submitting: text.submitting,
        accepted: text.accepted,
        rejected: text.rejected,
        unknown: text.unknown,
        limited: text.rateLimited,
    }[status]
}
