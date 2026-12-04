import type { QueryKey } from '@tanstack/react-query'
import type { ReactNode } from 'react'

import type { ParticipantSessionAccess } from '#/modules/participant-session/session-context'

import { dehydrate, HydrationBoundary, QueryClient } from '@tanstack/react-query'
import { render as renderComponent } from 'vitest-browser-react'

import { QueryProvider } from '#/components/providers/query-provider/query-provider'

export function testSession(ownerUserId: string): ParticipantSessionAccess {
    return {
        ownerUserId,
        runProtected: async (_owner, operation) => operation(),
        runAction: async (_owner, operation) => operation(),
    }
}

export async function render(ui: ReactNode, client = new QueryClient()) {
    return renderComponent(ui, {
        wrapper: ({ children }) => <QueryProvider queryClient={client}>{children}</QueryProvider>,
    })
}

export function TestQuerySnapshot({
    children,
    data,
    queryKey,
}: {
    children: ReactNode
    data: unknown
    queryKey: QueryKey
}) {
    const snapshot = new QueryClient()
    if (data !== undefined) {
        snapshot.setQueryData(queryKey, data)
    }
    return <HydrationBoundary state={dehydrate(snapshot)}>{children}</HydrationBoundary>
}
