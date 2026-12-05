import type {
    CancelRegistrationResponse,
    MyRegistrationItem,
    RegistrationHistoryPage,
} from '@repo/api'
import type { Query, QueryClient } from '@tanstack/react-query'

import type { ParticipantsSnapshot } from '#/modules/management/participant-query'

export function cancelledRegistration(
    registration: MyRegistrationItem,
    result: CancelRegistrationResponse,
): MyRegistrationItem {
    return {
        ...registration,
        status: result.cancellation.status,
        cancellation: result.cancellation,
        financial: result.financial,
        payment: result.financial.payments.length > 0 ? result.financial.payments : null,
        refund: result.refunds.length > 0 ? result.refunds : null,
        actions: {
            ...registration.actions,
            cancel: {
                ...registration.actions.cancel,
                allowed: false,
                reason: 'cancelled',
                financialConsequence: null,
            },
        },
    }
}

export async function acceptManagementCancellation(
    client: QueryClient,
    owner: string,
    eventId: string,
    result: CancelRegistrationResponse,
) {
    const { registrationId } = result.cancellation
    const history = ({ queryKey: key }: Query) =>
        key[0] === 'participant' &&
        key[1] === owner &&
        key[2] === 'admin-registration-history' &&
        key[4] === registrationId
    const participants = ({ queryKey: key }: Query) =>
        key[0] === 'participant' &&
        key[1] === owner &&
        key[2] === 'management-participants' &&
        key[5] === eventId
    const affected = (query: Query) =>
        history(query) ||
        participants(query) ||
        (query.queryKey[0] === 'participant' &&
            query.queryKey[1] === owner &&
            query.queryKey[2] === 'management-events')

    // Отмена queries отсекает ранний GET, даже если транспорт не выполнил abort.
    await client.cancelQueries({ predicate: affected })
    client.setQueriesData<RegistrationHistoryPage | string>({ predicate: history }, (snapshot) =>
        typeof snapshot === 'object'
            ? { ...snapshot, registration: cancelledRegistration(snapshot.registration, result) }
            : snapshot,
    )

    for (const query of client.getQueryCache().findAll({ predicate: participants })) {
        const status = String(query.queryKey[7])
        const includesCancelled = status === 'all' || status.split(',').includes('cancelled')
        client.setQueryData<ParticipantsSnapshot>(query.queryKey, (snapshot) =>
            typeof snapshot === 'object'
                ? {
                      ...snapshot,
                      items: snapshot.items.flatMap((item) => {
                          if (item.registrationId !== registrationId) {
                              return [item]
                          }

                          if (!includesCancelled) {
                              return []
                          }
                          return [
                              {
                                  ...item,
                                  status: result.cancellation.status,
                                  financial: result.financial,
                                  payment: result.financial.payments,
                                  refund: result.refunds,
                                  actions: {
                                      cancel:
                                          item.actions.cancel === null
                                              ? null
                                              : {
                                                    ...item.actions.cancel,
                                                    allowed: false,
                                                    reason: 'cancelled',
                                                    financialConsequence: null,
                                                },
                                  },
                              },
                          ]
                      }),
                  }
                : snapshot,
        )
    }

    // Количество мест и занятость берём только из нового серверного снимка.
    await client.invalidateQueries({ predicate: affected })
}
