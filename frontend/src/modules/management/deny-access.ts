import type { QueryClient } from '@tanstack/react-query'

import type { Scope } from '#/modules/management/participant-query'

import { cancellationContext } from '#/modules/registration/cancellation/context'

export function denyManagementAccess(
    client: QueryClient,
    owner: string,
    scope: Scope,
    eventId?: string,
) {
    const filters = {
        predicate: ({ queryKey: key }: { queryKey: readonly unknown[] }) =>
            key[0] === 'participant' &&
            key[1] === owner &&
            ((key[2] === 'management-events' && key[3] === scope) ||
                (key[2] === 'management-participants' &&
                    key[3] === scope &&
                    (eventId === undefined || key[5] === eventId)) ||
                (key[2] === 'admin-registration-history' && scope === 'admin') ||
                (key[2] === 'employee-occupancy-summary' &&
                    (eventId === undefined || key[3] === eventId))),
    }

    // Сначала останавливаем старые чтения: их поздний успех не должен отменять отказ.
    void client.cancelQueries(filters)

    for (const query of client.getQueryCache().findAll(filters)) {
        const resource = query.queryKey[2]

        if (resource === 'admin-registration-history') {
            const registrationId = query.queryKey[4]

            if (typeof registrationId === 'string') {
                const context = cancellationContext(() => sessionStorage, owner)
                const { operation } = context.load(registrationId)

                if (operation) {
                    context.remove(operation)
                }
            }
        }

        const denied = resource === 'management-events' ? null : 'forbidden'
        const snapshot =
            resource === 'employee-occupancy-summary' ? 'feature_access_denied' : denied

        client.setQueryData(query.queryKey, snapshot)
    }

    client.removeQueries({
        type: 'inactive',
        predicate: ({ queryKey: key }) =>
            key[0] === 'participant' &&
            key[1] === owner &&
            key[2] === 'preview' &&
            key.at(-1) === scope,
    })
}
