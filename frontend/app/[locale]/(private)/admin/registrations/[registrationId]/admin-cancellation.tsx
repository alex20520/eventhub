'use client'

import type { CancelRegistrationResponse } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { useQueryClient } from '@tanstack/react-query'
import { useMemo } from 'react'

import { denyManagementAccess } from '#/modules/management/deny-access'
import {
    ParticipantSessionContext,
    useParticipantSession,
} from '#/modules/participant-session/session-context'
import { CabinetCancellation } from '#/modules/registration/cancellation/dialog'
import {
    readAdminPreview,
    readAdminRecovery,
} from '@/[locale]/(private)/admin/registrations/[registrationId]/admin-cancellation-reads'

export function AdminCancellation({
    allowed,
    locale,
    onAccepted,
    registrationId,
}: {
    allowed?: boolean
    locale: Locale
    registrationId: string
    onAccepted?: (result: CancelRegistrationResponse) => void
}) {
    const session = useParticipantSession()
    const client = useQueryClient()
    const guardedSession = useMemo(() => {
        function checkAccess<T extends { status: number }>(owner: string, result: T | null) {
            if (result?.status === 403) {
                denyManagementAccess(client, owner, 'admin')
            }
            return result
        }

        const runProtected: typeof session.runProtected = async (owner, operation, options) =>
            checkAccess(owner, await session.runProtected(owner, operation, options))
        const runAction: typeof session.runAction = async (owner, operation, options) =>
            checkAccess(owner, await session.runAction(owner, operation, options))
        return { ...session, runProtected, runAction }
    }, [client, session])
    return (
        <ParticipantSessionContext value={guardedSession}>
            <CabinetCancellation
                allowed={allowed}
                locale={locale}
                registrationId={registrationId}
                scope="admin"
                readPreview={readAdminPreview}
                readRecovery={readAdminRecovery}
                triggerProps={{ variant: 'destructive' }}
                onAccepted={onAccepted}
            />
        </ParticipantSessionContext>
    )
}
