// ВНИМАНИЕ: файл сгенерирован из OpenAPI/Kubb. Не редактируйте вручную.

import type { Client, Options, RequestResult } from '../client'

import { queryOptions, type UseMutationOptions } from '@tanstack/react-query'

import { client } from '../client'
interface KeyOptions {
    baseUrl?: string
    body?: unknown
    cacheScope?: string
    client?: Client
    headers?: HeadersInit
    path?: object
    query?: object
}
const publicQueryHeaders = new Set(['accept', 'accept-language', 'content-type'])
export function createQueryKey(
    id: string,
    options: KeyOptions = {},
    tags: readonly string[] = [],
    infinite = false,
) {
    const config = (options.client ?? client).getConfig()
    const headers = new Headers(config.headers)
    for (const [name, value] of new Headers(options.headers)) headers.set(name, value)
    const entries = Array.from(headers)
    const cacheScope = options.cacheScope ?? config.cacheScope
    if (entries.some(([name]) => !publicQueryHeaders.has(name)) && !cacheScope) {
        throw new Error(
            'Query requests with private or custom headers require a non-secret cacheScope',
        )
    }
    return [
        {
            _id: id,
            baseUrl: options.baseUrl ?? config.baseUrl,
            body: options.body,
            cacheScope,
            headers:
                entries.length === 0
                    ? undefined
                    : Object.fromEntries(entries.filter(([name]) => publicQueryHeaders.has(name))),
            path: options.path,
            query: options.query,
            tags,
            ...(infinite ? { _infinite: true } : {}),
        },
    ] as const
}
import type {
    GetEmployeeOccupancySummaryOptions,
    GetEmployeeOccupancySummaryResponses,
} from './types/GetEmployeeOccupancySummary'

import { getEmployeeOccupancySummary } from './clients/getEmployeeOccupancySummary'
type GetEmployeeOccupancySummaryError = Exclude<
    RequestResult<GetEmployeeOccupancySummaryResponses>['error'],
    undefined
>
export const getEmployeeOccupancySummaryQueryKey = (
    options: Options<GetEmployeeOccupancySummaryOptions>,
) => createQueryKey('getEmployeeOccupancySummary', options, ['Management'])
export const getEmployeeOccupancySummaryOptions = (
    options: Options<GetEmployeeOccupancySummaryOptions>,
) =>
    queryOptions<
        RequestResult<GetEmployeeOccupancySummaryResponses, true>['data'],
        GetEmployeeOccupancySummaryError,
        RequestResult<GetEmployeeOccupancySummaryResponses, true>['data'],
        ReturnType<typeof getEmployeeOccupancySummaryQueryKey>
    >({
        queryKey: getEmployeeOccupancySummaryQueryKey(options),
        queryFn: async ({ queryKey, signal }) =>
            (
                await getEmployeeOccupancySummary({
                    ...options,
                    baseUrl: queryKey[0].baseUrl,
                    signal,
                    throwOnError: true,
                })
            ).data,
    })
import type { ListEventsOptions, ListEventsResponses } from './types/ListEvents'

import { listEvents } from './clients/listEvents'
type ListEventsError = Exclude<RequestResult<ListEventsResponses>['error'], undefined>
export const listEventsQueryKey = (options: Options<ListEventsOptions>) =>
    createQueryKey('listEvents', options, ['Events'])
export const listEventsOptions = (options: Options<ListEventsOptions>) =>
    queryOptions<
        RequestResult<ListEventsResponses, true>['data'],
        ListEventsError,
        RequestResult<ListEventsResponses, true>['data'],
        ReturnType<typeof listEventsQueryKey>
    >({
        queryKey: listEventsQueryKey(options),
        queryFn: async ({ queryKey, signal }) =>
            (
                await listEvents({
                    ...options,
                    baseUrl: queryKey[0].baseUrl,
                    signal,
                    throwOnError: true,
                })
            ).data,
    })
import type { GetEventOptions, GetEventResponses } from './types/GetEvent'

import { getEvent } from './clients/getEvent'
type GetEventError = Exclude<RequestResult<GetEventResponses>['error'], undefined>
export const getEventQueryKey = (options: Options<GetEventOptions>) =>
    createQueryKey('getEvent', options, ['Events'])
export const getEventOptions = (options: Options<GetEventOptions>) =>
    queryOptions<
        RequestResult<GetEventResponses, true>['data'],
        GetEventError,
        RequestResult<GetEventResponses, true>['data'],
        ReturnType<typeof getEventQueryKey>
    >({
        queryKey: getEventQueryKey(options),
        queryFn: async ({ queryKey, signal }) =>
            (
                await getEvent({
                    ...options,
                    baseUrl: queryKey[0].baseUrl,
                    signal,
                    throwOnError: true,
                })
            ).data,
    })
import type { RequestEmailCodeOptions, RequestEmailCodeResponses } from './types/RequestEmailCode'

import { requestEmailCode } from './clients/requestEmailCode'
type RequestEmailCodeError = Exclude<RequestResult<RequestEmailCodeResponses>['error'], undefined>
export const requestEmailCodeMutationKey = (
    options: Partial<Options<RequestEmailCodeOptions>> = {},
) => createQueryKey('requestEmailCode', options, ['Identity'])
export const requestEmailCodeMutation = (
    options: Partial<Options<RequestEmailCodeOptions>> = {},
): UseMutationOptions<
    RequestResult<RequestEmailCodeResponses, true>['data'],
    RequestEmailCodeError,
    Options<RequestEmailCodeOptions>
> => ({
    mutationKey: requestEmailCodeMutationKey(options),
    mutationFn: async (variables) =>
        (await requestEmailCode({ ...options, ...variables, throwOnError: true })).data,
})
import type { CreateSessionOptions, CreateSessionResponses } from './types/CreateSession'

import { createSession } from './clients/createSession'
type CreateSessionError = Exclude<RequestResult<CreateSessionResponses>['error'], undefined>
export const createSessionMutationKey = (options: Partial<Options<CreateSessionOptions>> = {}) =>
    createQueryKey('createSession', options, ['Identity'])
export const createSessionMutation = (
    options: Partial<Options<CreateSessionOptions>> = {},
): UseMutationOptions<
    RequestResult<CreateSessionResponses, true>['data'],
    CreateSessionError,
    Options<CreateSessionOptions>
> => ({
    mutationKey: createSessionMutationKey(options),
    mutationFn: async (variables) =>
        (await createSession({ ...options, ...variables, throwOnError: true })).data,
})
import type { GetSessionOptions, GetSessionResponses } from './types/GetSession'

import { getSession } from './clients/getSession'
type GetSessionError = Exclude<RequestResult<GetSessionResponses>['error'], undefined>
export const getSessionQueryKey = (options: Options<GetSessionOptions> = {}) =>
    createQueryKey('getSession', options, ['Identity'])
export const getSessionOptions = (options: Options<GetSessionOptions> = {}) =>
    queryOptions<
        RequestResult<GetSessionResponses, true>['data'],
        GetSessionError,
        RequestResult<GetSessionResponses, true>['data'],
        ReturnType<typeof getSessionQueryKey>
    >({
        queryKey: getSessionQueryKey(options),
        queryFn: async ({ queryKey, signal }) =>
            (
                await getSession({
                    ...options,
                    baseUrl: queryKey[0].baseUrl,
                    signal,
                    throwOnError: true,
                })
            ).data,
    })
import type { RevokeSessionOptions, RevokeSessionResponses } from './types/RevokeSession'

import { revokeSession } from './clients/revokeSession'
type RevokeSessionError = Exclude<RequestResult<RevokeSessionResponses>['error'], undefined>
export const revokeSessionMutationKey = (options: Partial<Options<RevokeSessionOptions>> = {}) =>
    createQueryKey('revokeSession', options, ['Identity'])
export const revokeSessionMutation = (
    options: Partial<Options<RevokeSessionOptions>> = {},
): UseMutationOptions<
    RequestResult<RevokeSessionResponses, true>['data'],
    RevokeSessionError,
    Options<RevokeSessionOptions>
> => ({
    mutationKey: revokeSessionMutationKey(options),
    mutationFn: async (variables) =>
        (await revokeSession({ ...options, ...variables, throwOnError: true })).data,
})
import type {
    ListOrganizerEventsOptions,
    ListOrganizerEventsResponses,
} from './types/ListOrganizerEvents'

import { listOrganizerEvents } from './clients/listOrganizerEvents'
type ListOrganizerEventsError = Exclude<
    RequestResult<ListOrganizerEventsResponses>['error'],
    undefined
>
export const listOrganizerEventsQueryKey = (options: Options<ListOrganizerEventsOptions> = {}) =>
    createQueryKey('listOrganizerEvents', options, ['Management'])
export const listOrganizerEventsOptions = (options: Options<ListOrganizerEventsOptions> = {}) =>
    queryOptions<
        RequestResult<ListOrganizerEventsResponses, true>['data'],
        ListOrganizerEventsError,
        RequestResult<ListOrganizerEventsResponses, true>['data'],
        ReturnType<typeof listOrganizerEventsQueryKey>
    >({
        queryKey: listOrganizerEventsQueryKey(options),
        queryFn: async ({ queryKey, signal }) =>
            (
                await listOrganizerEvents({
                    ...options,
                    baseUrl: queryKey[0].baseUrl,
                    signal,
                    throwOnError: true,
                })
            ).data,
    })
import type { ListAdminEventsOptions, ListAdminEventsResponses } from './types/ListAdminEvents'

import { listAdminEvents } from './clients/listAdminEvents'
type ListAdminEventsError = Exclude<RequestResult<ListAdminEventsResponses>['error'], undefined>
export const listAdminEventsQueryKey = (options: Options<ListAdminEventsOptions> = {}) =>
    createQueryKey('listAdminEvents', options, ['Management'])
export const listAdminEventsOptions = (options: Options<ListAdminEventsOptions> = {}) =>
    queryOptions<
        RequestResult<ListAdminEventsResponses, true>['data'],
        ListAdminEventsError,
        RequestResult<ListAdminEventsResponses, true>['data'],
        ReturnType<typeof listAdminEventsQueryKey>
    >({
        queryKey: listAdminEventsQueryKey(options),
        queryFn: async ({ queryKey, signal }) =>
            (
                await listAdminEvents({
                    ...options,
                    baseUrl: queryKey[0].baseUrl,
                    signal,
                    throwOnError: true,
                })
            ).data,
    })
import type {
    ListOrganizerParticipantsOptions,
    ListOrganizerParticipantsResponses,
} from './types/ListOrganizerParticipants'

import { listOrganizerParticipants } from './clients/listOrganizerParticipants'
type ListOrganizerParticipantsError = Exclude<
    RequestResult<ListOrganizerParticipantsResponses>['error'],
    undefined
>
export const listOrganizerParticipantsQueryKey = (
    options: Options<ListOrganizerParticipantsOptions>,
) => createQueryKey('listOrganizerParticipants', options, ['Management'])
export const listOrganizerParticipantsOptions = (
    options: Options<ListOrganizerParticipantsOptions>,
) =>
    queryOptions<
        RequestResult<ListOrganizerParticipantsResponses, true>['data'],
        ListOrganizerParticipantsError,
        RequestResult<ListOrganizerParticipantsResponses, true>['data'],
        ReturnType<typeof listOrganizerParticipantsQueryKey>
    >({
        queryKey: listOrganizerParticipantsQueryKey(options),
        queryFn: async ({ queryKey, signal }) =>
            (
                await listOrganizerParticipants({
                    ...options,
                    baseUrl: queryKey[0].baseUrl,
                    signal,
                    throwOnError: true,
                })
            ).data,
    })
import type {
    ListAdminParticipantsOptions,
    ListAdminParticipantsResponses,
} from './types/ListAdminParticipants'

import { listAdminParticipants } from './clients/listAdminParticipants'
type ListAdminParticipantsError = Exclude<
    RequestResult<ListAdminParticipantsResponses>['error'],
    undefined
>
export const listAdminParticipantsQueryKey = (options: Options<ListAdminParticipantsOptions>) =>
    createQueryKey('listAdminParticipants', options, ['Management'])
export const listAdminParticipantsOptions = (options: Options<ListAdminParticipantsOptions>) =>
    queryOptions<
        RequestResult<ListAdminParticipantsResponses, true>['data'],
        ListAdminParticipantsError,
        RequestResult<ListAdminParticipantsResponses, true>['data'],
        ReturnType<typeof listAdminParticipantsQueryKey>
    >({
        queryKey: listAdminParticipantsQueryKey(options),
        queryFn: async ({ queryKey, signal }) =>
            (
                await listAdminParticipants({
                    ...options,
                    baseUrl: queryKey[0].baseUrl,
                    signal,
                    throwOnError: true,
                })
            ).data,
    })
import type {
    GetRegistrationHistoryOptions,
    GetRegistrationHistoryResponses,
} from './types/GetRegistrationHistory'

import { getRegistrationHistory } from './clients/getRegistrationHistory'
type GetRegistrationHistoryError = Exclude<
    RequestResult<GetRegistrationHistoryResponses>['error'],
    undefined
>
export const getRegistrationHistoryQueryKey = (options: Options<GetRegistrationHistoryOptions>) =>
    createQueryKey('getRegistrationHistory', options, ['Management'])
export const getRegistrationHistoryOptions = (options: Options<GetRegistrationHistoryOptions>) =>
    queryOptions<
        RequestResult<GetRegistrationHistoryResponses, true>['data'],
        GetRegistrationHistoryError,
        RequestResult<GetRegistrationHistoryResponses, true>['data'],
        ReturnType<typeof getRegistrationHistoryQueryKey>
    >({
        queryKey: getRegistrationHistoryQueryKey(options),
        queryFn: async ({ queryKey, signal }) =>
            (
                await getRegistrationHistory({
                    ...options,
                    baseUrl: queryKey[0].baseUrl,
                    signal,
                    throwOnError: true,
                })
            ).data,
    })
import type {
    CreateGroupPaymentOptions,
    CreateGroupPaymentResponses,
} from './types/CreateGroupPayment'

import { createGroupPayment } from './clients/createGroupPayment'
type CreateGroupPaymentError = Exclude<
    RequestResult<CreateGroupPaymentResponses>['error'],
    undefined
>
export const createGroupPaymentMutationKey = (
    options: Partial<Options<CreateGroupPaymentOptions>> = {},
) => createQueryKey('createGroupPayment', options, ['Payments'])
export const createGroupPaymentMutation = (
    options: Partial<Options<CreateGroupPaymentOptions>> = {},
): UseMutationOptions<
    RequestResult<CreateGroupPaymentResponses, true>['data'],
    CreateGroupPaymentError,
    Options<CreateGroupPaymentOptions>
> => ({
    mutationKey: createGroupPaymentMutationKey(options),
    mutationFn: async (variables) =>
        (await createGroupPayment({ ...options, ...variables, throwOnError: true })).data,
})
import type {
    GetGroupPaymentStatusOptions,
    GetGroupPaymentStatusResponses,
} from './types/GetGroupPaymentStatus'

import { getGroupPaymentStatus } from './clients/getGroupPaymentStatus'
type GetGroupPaymentStatusError = Exclude<
    RequestResult<GetGroupPaymentStatusResponses>['error'],
    undefined
>
export const getGroupPaymentStatusQueryKey = (options: Options<GetGroupPaymentStatusOptions>) =>
    createQueryKey('getGroupPaymentStatus', options, ['Payments'])
export const getGroupPaymentStatusOptions = (options: Options<GetGroupPaymentStatusOptions>) =>
    queryOptions<
        RequestResult<GetGroupPaymentStatusResponses, true>['data'],
        GetGroupPaymentStatusError,
        RequestResult<GetGroupPaymentStatusResponses, true>['data'],
        ReturnType<typeof getGroupPaymentStatusQueryKey>
    >({
        queryKey: getGroupPaymentStatusQueryKey(options),
        queryFn: async ({ queryKey, signal }) =>
            (
                await getGroupPaymentStatus({
                    ...options,
                    baseUrl: queryKey[0].baseUrl,
                    signal,
                    throwOnError: true,
                })
            ).data,
    })
import type {
    GetMyActiveEventRegistrationOptions,
    GetMyActiveEventRegistrationResponses,
} from './types/GetMyActiveEventRegistration'

import { getMyActiveEventRegistration } from './clients/getMyActiveEventRegistration'
type GetMyActiveEventRegistrationError = Exclude<
    RequestResult<GetMyActiveEventRegistrationResponses>['error'],
    undefined
>
export const getMyActiveEventRegistrationQueryKey = (
    options: Options<GetMyActiveEventRegistrationOptions>,
) => createQueryKey('getMyActiveEventRegistration', options, ['Registrations'])
export const getMyActiveEventRegistrationOptions = (
    options: Options<GetMyActiveEventRegistrationOptions>,
) =>
    queryOptions<
        RequestResult<GetMyActiveEventRegistrationResponses, true>['data'],
        GetMyActiveEventRegistrationError,
        RequestResult<GetMyActiveEventRegistrationResponses, true>['data'],
        ReturnType<typeof getMyActiveEventRegistrationQueryKey>
    >({
        queryKey: getMyActiveEventRegistrationQueryKey(options),
        queryFn: async ({ queryKey, signal }) =>
            (
                await getMyActiveEventRegistration({
                    ...options,
                    baseUrl: queryKey[0].baseUrl,
                    signal,
                    throwOnError: true,
                })
            ).data,
    })
import type {
    CreateRegistrationGroupOptions,
    CreateRegistrationGroupResponses,
} from './types/CreateRegistrationGroup'

import { createRegistrationGroup } from './clients/createRegistrationGroup'
type CreateRegistrationGroupError = Exclude<
    RequestResult<CreateRegistrationGroupResponses>['error'],
    undefined
>
export const createRegistrationGroupMutationKey = (
    options: Partial<Options<CreateRegistrationGroupOptions>> = {},
) => createQueryKey('createRegistrationGroup', options, ['Registrations'])
export const createRegistrationGroupMutation = (
    options: Partial<Options<CreateRegistrationGroupOptions>> = {},
): UseMutationOptions<
    RequestResult<CreateRegistrationGroupResponses, true>['data'],
    CreateRegistrationGroupError,
    Options<CreateRegistrationGroupOptions>
> => ({
    mutationKey: createRegistrationGroupMutationKey(options),
    mutationFn: async (variables) =>
        (await createRegistrationGroup({ ...options, ...variables, throwOnError: true })).data,
})
import type {
    CancelRegistrationOptions,
    CancelRegistrationResponses,
} from './types/CancelRegistration'

import { cancelRegistration } from './clients/cancelRegistration'
type CancelRegistrationError = Exclude<
    RequestResult<CancelRegistrationResponses>['error'],
    undefined
>
export const cancelRegistrationMutationKey = (
    options: Partial<Options<CancelRegistrationOptions>> = {},
) => createQueryKey('cancelRegistration', options, ['Registrations'])
export const cancelRegistrationMutation = (
    options: Partial<Options<CancelRegistrationOptions>> = {},
): UseMutationOptions<
    RequestResult<CancelRegistrationResponses, true>['data'],
    CancelRegistrationError,
    Options<CancelRegistrationOptions>
> => ({
    mutationKey: cancelRegistrationMutationKey(options),
    mutationFn: async (variables) =>
        (await cancelRegistration({ ...options, ...variables, throwOnError: true })).data,
})
import type {
    ListCabinetEventsOptions,
    ListCabinetEventsResponses,
} from './types/ListCabinetEvents'

import { listCabinetEvents } from './clients/listCabinetEvents'
type ListCabinetEventsError = Exclude<RequestResult<ListCabinetEventsResponses>['error'], undefined>
export const listCabinetEventsQueryKey = (options: Options<ListCabinetEventsOptions>) =>
    createQueryKey('listCabinetEvents', options, ['Registrations'])
export const listCabinetEventsOptions = (options: Options<ListCabinetEventsOptions>) =>
    queryOptions<
        RequestResult<ListCabinetEventsResponses, true>['data'],
        ListCabinetEventsError,
        RequestResult<ListCabinetEventsResponses, true>['data'],
        ReturnType<typeof listCabinetEventsQueryKey>
    >({
        queryKey: listCabinetEventsQueryKey(options),
        queryFn: async ({ queryKey, signal }) =>
            (
                await listCabinetEvents({
                    ...options,
                    baseUrl: queryKey[0].baseUrl,
                    signal,
                    throwOnError: true,
                })
            ).data,
    })
import type {
    ListMyRegistrationsOptions,
    ListMyRegistrationsResponses,
} from './types/ListMyRegistrations'

import { listMyRegistrations } from './clients/listMyRegistrations'
type ListMyRegistrationsError = Exclude<
    RequestResult<ListMyRegistrationsResponses>['error'],
    undefined
>
export const listMyRegistrationsQueryKey = (options: Options<ListMyRegistrationsOptions>) =>
    createQueryKey('listMyRegistrations', options, ['Registrations'])
export const listMyRegistrationsOptions = (options: Options<ListMyRegistrationsOptions>) =>
    queryOptions<
        RequestResult<ListMyRegistrationsResponses, true>['data'],
        ListMyRegistrationsError,
        RequestResult<ListMyRegistrationsResponses, true>['data'],
        ReturnType<typeof listMyRegistrationsQueryKey>
    >({
        queryKey: listMyRegistrationsQueryKey(options),
        queryFn: async ({ queryKey, signal }) =>
            (
                await listMyRegistrations({
                    ...options,
                    baseUrl: queryKey[0].baseUrl,
                    signal,
                    throwOnError: true,
                })
            ).data,
    })
import type {
    GetMyRegistrationOptions,
    GetMyRegistrationResponses,
} from './types/GetMyRegistration'

import { getMyRegistration } from './clients/getMyRegistration'
type GetMyRegistrationError = Exclude<RequestResult<GetMyRegistrationResponses>['error'], undefined>
export const getMyRegistrationQueryKey = (options: Options<GetMyRegistrationOptions>) =>
    createQueryKey('getMyRegistration', options, ['Registrations'])
export const getMyRegistrationOptions = (options: Options<GetMyRegistrationOptions>) =>
    queryOptions<
        RequestResult<GetMyRegistrationResponses, true>['data'],
        GetMyRegistrationError,
        RequestResult<GetMyRegistrationResponses, true>['data'],
        ReturnType<typeof getMyRegistrationQueryKey>
    >({
        queryKey: getMyRegistrationQueryKey(options),
        queryFn: async ({ queryKey, signal }) =>
            (
                await getMyRegistration({
                    ...options,
                    baseUrl: queryKey[0].baseUrl,
                    signal,
                    throwOnError: true,
                })
            ).data,
    })
import type {
    GetMyEventRegistrationOptions,
    GetMyEventRegistrationResponses,
} from './types/GetMyEventRegistration'

import { getMyEventRegistration } from './clients/getMyEventRegistration'
type GetMyEventRegistrationError = Exclude<
    RequestResult<GetMyEventRegistrationResponses>['error'],
    undefined
>
export const getMyEventRegistrationQueryKey = (options: Options<GetMyEventRegistrationOptions>) =>
    createQueryKey('getMyEventRegistration', options, ['Registrations'])
export const getMyEventRegistrationOptions = (options: Options<GetMyEventRegistrationOptions>) =>
    queryOptions<
        RequestResult<GetMyEventRegistrationResponses, true>['data'],
        GetMyEventRegistrationError,
        RequestResult<GetMyEventRegistrationResponses, true>['data'],
        ReturnType<typeof getMyEventRegistrationQueryKey>
    >({
        queryKey: getMyEventRegistrationQueryKey(options),
        queryFn: async ({ queryKey, signal }) =>
            (
                await getMyEventRegistration({
                    ...options,
                    baseUrl: queryKey[0].baseUrl,
                    signal,
                    throwOnError: true,
                })
            ).data,
    })
import type {
    GetMyRegistrationGroupOptions,
    GetMyRegistrationGroupResponses,
} from './types/GetMyRegistrationGroup'

import { getMyRegistrationGroup } from './clients/getMyRegistrationGroup'
type GetMyRegistrationGroupError = Exclude<
    RequestResult<GetMyRegistrationGroupResponses>['error'],
    undefined
>
export const getMyRegistrationGroupQueryKey = (options: Options<GetMyRegistrationGroupOptions>) =>
    createQueryKey('getMyRegistrationGroup', options, ['Registrations'])
export const getMyRegistrationGroupOptions = (options: Options<GetMyRegistrationGroupOptions>) =>
    queryOptions<
        RequestResult<GetMyRegistrationGroupResponses, true>['data'],
        GetMyRegistrationGroupError,
        RequestResult<GetMyRegistrationGroupResponses, true>['data'],
        ReturnType<typeof getMyRegistrationGroupQueryKey>
    >({
        queryKey: getMyRegistrationGroupQueryKey(options),
        queryFn: async ({ queryKey, signal }) =>
            (
                await getMyRegistrationGroup({
                    ...options,
                    baseUrl: queryKey[0].baseUrl,
                    signal,
                    throwOnError: true,
                })
            ).data,
    })
