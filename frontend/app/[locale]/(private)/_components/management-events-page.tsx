import type { ManagementEvents } from '@repo/api'

import { redirect } from 'next/navigation'
import { Suspense } from 'react'

import { QuerySnapshot } from '#/components/providers/query-provider/query-snapshot'
import { serverEnvironment } from '#/env/server'
import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { participantKeys } from '#/modules/participant-session/query-keys'

import { readCabinetRoute } from '../cabinet/_components/cabinet-read'
import { CabinetRouteShell } from '../cabinet/_components/cabinet-route'
import { ManagementEventsReader } from './management-events-reader'

export interface ManagementPageProps {
    searchParams: Promise<Record<string, string | string[] | undefined>>
}

type Props = ManagementPageProps & { scope: 'admin' | 'organizer' }

export async function ManagementEventsPage(props: Props) {
    const locale = await getLocale()
    return (
        <Suspense fallback={<p role="status">{getMessages(locale).auth.checkingSession}</p>}>
            <EventList {...props} />
        </Suspense>
    )
}

async function EventList({ scope, searchParams }: Props) {
    const [locale, search] = await Promise.all([getLocale(), searchParams])
    const raw = search.page
    const base = localizedPath(`/${scope}`, locale)
    const page =
        typeof raw === 'string' && /^[1-9]\d*$/.test(raw) && Number(raw) <= 2_147_483_647
            ? Number(raw)
            : 1
    const href = (n: number) => (n === 1 ? base : `${base}?page=${n}`)
    const returnPath = href(page)

    if (
        (raw !== undefined && raw !== String(page)) ||
        Object.keys(search).some((k) => k !== 'page')
    ) {
        redirect(returnPath)
    }

    const result = await readCabinetRoute<ManagementEvents>(
        locale,
        returnPath,
        async (cabinet) => cabinet.listManagementEvents(scope, locale, page),
        'forbidden',
    )
    const labels = getMessages(locale).management
    const title = labels[scope]
    return (
        <CabinetRouteShell
            recheckAccessOnRestore
            locale={locale}
            ownerUserId={result.ownerUserId}
            title={title}
            returnPath={returnPath}
        >
            <QuerySnapshot
                queryKey={participantKeys.managementEvents(
                    result.ownerUserId ?? '',
                    scope,
                    locale,
                    page,
                )}
                data={
                    result.status === 'ready'
                        ? result.data
                        : result.status === 'unavailable'
                          ? null
                          : undefined
                }
            >
                <ManagementEventsReader
                    scope={scope}
                    locale={locale}
                    page={page}
                    bitrixAdminUrl={serverEnvironment.BITRIX_ADMIN_URL}
                />
            </QuerySnapshot>
        </CabinetRouteShell>
    )
}
