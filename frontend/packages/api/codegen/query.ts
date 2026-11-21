// ВНИМАНИЕ: файл сгенерирован из OpenAPI/Kubb. Не редактируйте вручную.

import type { Client, Options, RequestResult } from '../client'

import { queryOptions } from '@tanstack/react-query'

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
