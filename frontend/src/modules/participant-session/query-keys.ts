import type { QueryClient } from '@tanstack/react-query'

import type { Locale } from '#/i18n/messages'
import type { CabinetPeriod } from '#/modules/cabinet/list'

export const participantKeys = {
    booking: (owner: string | null, locale: Locale, eventId: string) =>
        ['participant', owner, 'booking', locale, eventId] as const,
    list: (owner: string, locale: Locale, period: CabinetPeriod, page: number) =>
        ['participant', owner, 'list', locale, period, page] as const,
    detail: (owner: string, kind: string, locale: Locale, id: string) =>
        ['participant', owner, 'detail', kind, locale, id] as const,
    checkout: (owner: string, locale: Locale, groupId: string) =>
        ['participant', owner, 'checkout', locale, groupId] as const,
    preview: (owner: string, locale: Locale, registrationId: string) =>
        ['participant', owner, 'preview', locale, registrationId] as const,
    paymentStatus: (owner: string, eventId: string, groupId: string) =>
        ['participant', owner, 'payment-status', eventId, groupId] as const,
}

export async function invalidateRegistrationQueries(
    client: QueryClient,
    owner: string,
    groupId: string,
    eventId?: string,
) {
    // Видимый checkout или кабинет перечитывает себя один раз в обработчике подтверждения.
    return client.invalidateQueries({
        refetchType: 'none',
        predicate: ({ queryKey: [scope, queryOwner, resource, ...params] }) =>
            scope === 'participant' &&
            queryOwner === owner &&
            (resource === 'list' ||
                resource === 'preview' ||
                (resource === 'booking' && (eventId === undefined || params.at(-1) === eventId)) ||
                (['checkout', 'detail', 'payment-status'].includes(String(resource)) &&
                    params.at(-1) === groupId)),
    })
}
