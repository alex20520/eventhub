import type { ParticipantsSnapshot, Scope } from '#/modules/management/participant-query'

import { redirect } from 'next/navigation'
import { Suspense } from 'react'

import { QuerySnapshot } from '#/components/providers/query-provider/query-snapshot'
import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { participantHref, selectedStatus } from '#/modules/management/participant-query'
import { participantKeys } from '#/modules/participant-session/query-keys'

import { readCabinetRoute } from '../cabinet/_components/cabinet-read'
import { CabinetRouteShell } from '../cabinet/_components/cabinet-route'
import { ManagementParticipantsReader } from './management-participants-reader'

export interface ParticipantsProps {
    params: Promise<{ eventId: string }>
    searchParams: Promise<Record<string, string | string[] | undefined>>
}

type Props = ParticipantsProps & { scope: Scope }

export async function ManagementParticipantsPage(props: Props) {
    const locale = await getLocale()
    return (
        <Suspense fallback={<p role="status">{getMessages(locale).auth.checkingSession}</p>}>
            <Participants {...props} />
        </Suspense>
    )
}

async function Participants({ params, scope, searchParams }: Props) {
    const [{ eventId }, search, locale] = await Promise.all([params, searchParams, getLocale()])
    const raw = search.page
    const page =
        typeof raw === 'string' && /^[1-9]\d*$/.test(raw) && Number(raw) <= 2_147_483_647
            ? Number(raw)
            : 1
    const status = selectedStatus(search.status)
    const returnPath = participantHref(scope, locale, eventId, page, status)

    if (
        (raw !== undefined && raw !== String(page)) ||
        (search.status !== undefined && search.status !== status) ||
        Object.keys(search).some((k) => k !== 'status' && k !== 'page')
    ) {
        redirect(returnPath)
    }

    const result = await readCabinetRoute<ParticipantsSnapshot>(
        locale,
        returnPath,
        async (cabinet) => cabinet.listManagementParticipants(scope, eventId, locale, page, status),
        ['forbidden', 'event_not_found'],
    )
    let data: ParticipantsSnapshot | undefined

    if (result.status === 'ready') {
        data = result.data
    } else if (result.status === 'unavailable') {
        data = result.code === 'forbidden' ? 'forbidden' : 'missing'
    }
    return (
        <CabinetRouteShell
            recheckAccessOnRestore
            locale={locale}
            ownerUserId={result.ownerUserId}
            title={getMessages(locale).management.participants}
            returnPath={returnPath}
        >
            <QuerySnapshot
                queryKey={participantKeys.managementParticipants(
                    result.ownerUserId ?? '',
                    scope,
                    locale,
                    eventId,
                    page,
                    status,
                )}
                data={data}
            >
                <ManagementParticipantsReader {...{ scope, locale, eventId, page, status }} />
            </QuerySnapshot>
        </CabinetRouteShell>
    )
}
