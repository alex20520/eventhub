import type { QueryKey } from '@tanstack/react-query'
import type { ReactNode } from 'react'

import { dehydrate, HydrationBoundary } from '@tanstack/react-query'

import { getQueryClient } from '#/utils/get-query-client'

import 'server-only'

export function QuerySnapshot({
    children,
    data,
    queryKey,
}: {
    children: ReactNode
    data: unknown
    queryKey: QueryKey
}) {
    const client = getQueryClient()

    if (data !== undefined) {
        client.setQueryData(queryKey, data)
    }
    return <HydrationBoundary state={dehydrate(client)}>{children}</HydrationBoundary>
}
