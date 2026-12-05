import type { Locale } from '#/i18n/messages'
import type { ParticipantsSnapshot, Scope } from '#/modules/management/participant-query'

import Link from 'next/link'
import { redirect } from 'next/navigation'
import { Suspense } from 'react'

import { QuerySnapshot } from '#/components/providers/query-provider/query-snapshot'
import { serverEnvironment } from '#/env/server'
import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import {
    managementPage,
    participantHref,
    selectedStatus,
} from '#/modules/management/participant-query'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { getParticipantSession } from '#/server/participant-session'

import { cabinetAuthHref, readCabinetRoute } from '../cabinet/_components/cabinet-read'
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
    const page = managementPage(raw)
    const status = Object.keys(search).some((key) => key.startsWith('status['))
        ? null
        : selectedStatus(search.status)

    if (status === null) {
        return (
            <InvalidFilter
                locale={locale}
                scope={scope}
                resetPath={participantHref(scope, locale, eventId, 1, 'confirmed')}
            />
        )
    }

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
            locale={locale}
            ownerUserId={result.ownerUserId}
            title={getMessages(locale).management.participants}
            returnPath={returnPath}
            showTitle={false}
            showNavigation={false}
            recheckAccessOnRestore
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
                <ManagementParticipantsReader
                    bitrixAdminUrl={serverEnvironment.BITRIX_ADMIN_URL}
                    {...{ scope, locale, eventId }}
                />
            </QuerySnapshot>
        </CabinetRouteShell>
    )
}

async function InvalidFilter({
    locale,
    resetPath,
    scope,
}: {
    locale: Locale
    resetPath: string
    scope: Scope
}) {
    const labels = getMessages(locale).management
    const session = await getParticipantSession()

    if (session === null || session.response?.status === 401) {
        redirect(cabinetAuthHref(locale, resetPath, true))
    }

    if (!session.data) {
        return <p role="alert">{labels.participantsFailed}</p>
    }

    if (!session.data.user.roles.includes(scope === 'admin' ? 'ROLE_ADMIN' : 'ROLE_ORGANIZER')) {
        return <p role="alert">{labels.forbidden}</p>
    }
    return (
        <section>
            <p role="alert">{labels.invalidStatus}</p>
            <Link prefetch={false} href={resetPath}>
                {labels.reset}
            </Link>
        </section>
    )
}
