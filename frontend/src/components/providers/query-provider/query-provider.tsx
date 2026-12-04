'use client'

import type { QueryClient } from '@tanstack/react-query'
import type { ReactNode } from 'react'

import { QueryClientProvider } from '@tanstack/react-query'
import { useEffect } from 'react'

import { subscribeCookieChange, subscribeParticipantSession } from '#/modules/participant-session/session-sync'
import { getQueryClient } from '#/utils/get-query-client'

export function QueryProvider({
    children,
    queryClient = getQueryClient(),
}: {
    children: ReactNode
    queryClient?: QueryClient
}) {
    useEffect(() => {
        const focus = () => {
            if (document.visibilityState === 'visible') {
                queryClient.getQueryCache().onFocus()
            }
        }

        window.addEventListener('focus', focus)
        const unsubscribeCookie = subscribeCookieChange(() => {
            queryClient.removeQueries({ queryKey: ['participant'] })
        })
        const unsubscribe = subscribeParticipantSession(queryClient, (session) => {
            const owner = session.status === 'authenticated' ? session.ownerUserId : null
            queryClient.removeQueries({
                predicate: ({ queryKey }) => queryKey[0] === 'participant' && queryKey[1] !== owner,
            })
        })

        return () => {
            window.removeEventListener('focus', focus)
            unsubscribeCookie()
            unsubscribe()
        }
    }, [queryClient])

    return <QueryClientProvider client={queryClient}>{children}</QueryClientProvider>
}
