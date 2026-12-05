import type { HistorySnapshot } from './registration-history-reader'

import { Suspense } from 'react'

import { QuerySnapshot } from '#/components/providers/query-provider/query-snapshot'
import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import {
    managementPage,
    registrationCardHref,
    selectedStatus,
} from '#/modules/management/participant-query'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { readCabinetRoute } from '@/[locale]/(private)/cabinet/_components/cabinet-read'
import { CabinetRouteShell } from '@/[locale]/(private)/cabinet/_components/cabinet-route'

import { RegistrationHistoryReader } from './registration-history-reader'

export const metadata = { robots: { index: false, follow: false } }
export const instant = false

interface Props {
    params: Promise<{ registrationId: string }>
    searchParams: Promise<Record<string, string | string[] | undefined>>
}

export default async function Page(props: Props) {
    const locale = await getLocale()
    return (
        <Suspense fallback={<p role="status">{getMessages(locale).auth.checkingSession}</p>}>
            <RegistrationCard {...props} />
        </Suspense>
    )
}

async function RegistrationCard({ params, searchParams }: Props) {
    const [{ registrationId }, search, locale] = await Promise.all([
        params,
        searchParams,
        getLocale(),
    ])
    const listPage = managementPage(search.listPage)
    const status = selectedStatus(search.status) ?? 'confirmed'
    const page = managementPage(search.page)
    const path = registrationCardHref(locale, registrationId, listPage, status, page)
    const result = await readCabinetRoute(
        locale,
        path,
        async (cabinet) => cabinet.getRegistrationHistory(registrationId, locale, page),
        ['forbidden', 'registration_not_found'],
    )
    const labels = getMessages(locale).management
    let data: HistorySnapshot | undefined

    if (result.status === 'ready') {
        data = result.data
    } else if (result.status === 'unavailable') {
        data = result.code === 'forbidden' ? 'forbidden' : 'missing'
    }
    return (
        <CabinetRouteShell
            locale={locale}
            ownerUserId={result.ownerUserId}
            returnPath={path}
            title={labels.participant}
            showNavigation={false}
            showTitle={false}
            recheckAccessOnRestore
        >
            <QuerySnapshot
                queryKey={participantKeys.registrationHistory(
                    result.ownerUserId ?? '',
                    locale,
                    registrationId,
                    page,
                )}
                data={data}
            >
                <RegistrationHistoryReader
                    {...{ locale, registrationId, page, listPage, status }}
                />
            </QuerySnapshot>
        </CabinetRouteShell>
    )
}
