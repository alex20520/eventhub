import type { Locale } from '#/i18n/messages'
import type { CabinetPeriod } from '#/modules/cabinet/list'
import type { ParticipantReadSession } from '#/modules/participant-session/participant-get'

import { cabinetEventsSchema } from '#/modules/cabinet/list'
import { participantGet } from '#/modules/participant-session/participant-get'

export async function readCabinetEvents(
    session: ParticipantReadSession,
    {
        locale,
        page,
        period,
        signal,
    }: {
        locale: Locale
        page: number
        period: CabinetPeriod
        signal: AbortSignal
    },
) {
    const search = new URLSearchParams({ locale, period, page: String(page) })
    const response = await participantGet(session, `/api/participant/cabinet-events?${search}`, {
        signal,
    })

    if (response?.status !== 200) {
        throw new Error('cabinet_list_read_failed')
    }

    return cabinetEventsSchema.parse(await response.json())
}
