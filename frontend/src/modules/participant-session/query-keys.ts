import type { Query, QueryClient } from '@tanstack/react-query'

import type { Locale } from '#/i18n/messages'
import type { CabinetPeriod } from '#/modules/cabinet/list'

export const participantKeys = {
    employeeSummary: (owner: string, eventId: string) =>
        ['participant', owner, 'employee-occupancy-summary', eventId] as const,
    registrationHistory: (owner: string, locale: Locale, id: string, page: number) =>
        ['participant', owner, 'admin-registration-history', locale, id, page] as const,
    managementEvents: (owner: string, scope: 'admin' | 'organizer', locale: Locale, page: number) =>
        ['participant', owner, 'management-events', scope, locale, page] as const,
    managementParticipants: (
        owner: string,
        scope: 'admin' | 'organizer',
        locale: Locale,
        eventId: string,
        page: number,
        status: string,
    ) =>
        [
            'participant',
            owner,
            'management-participants',
            scope,
            locale,
            eventId,
            page,
            status,
        ] as const,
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
    registrationId?: string,
) {
    // Видимый checkout или кабинет перечитывает себя один раз в обработчике подтверждения.
    const predicate = ({ queryKey: [scope, queryOwner, resource, ...params] }: Query) =>
        scope === 'participant' &&
        queryOwner === owner &&
        (resource === 'list' ||
            (resource === 'detail' && params[0] === 'place' && params.at(-1) === registrationId) ||
            resource === 'preview' ||
            (resource === 'booking' && (eventId === undefined || params.at(-1) === eventId)) ||
            (['checkout', 'detail', 'payment-status'].includes(String(resource)) &&
                params.at(-1) === groupId))

    if (registrationId !== undefined) {
        void client.cancelQueries({ predicate })
    }
    return client.invalidateQueries({ predicate, refetchType: 'none' })
}
