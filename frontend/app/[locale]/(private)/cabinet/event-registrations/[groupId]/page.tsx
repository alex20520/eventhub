import { Suspense } from 'react'

import { QuerySnapshot } from '#/components/providers/query-provider/query-snapshot'
import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { parseDetail } from '#/modules/cabinet/detail'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { CabinetDetailReader } from '@/[locale]/(private)/cabinet/_components/cabinet-detail-reader'
import { CabinetPlaceHeader } from '@/[locale]/(private)/cabinet/_components/cabinet-place-record'
import { readCabinetRoute } from '@/[locale]/(private)/cabinet/_components/cabinet-read'
import {
    CabinetReadError,
    CabinetRouteShell,
} from '@/[locale]/(private)/cabinet/_components/cabinet-route'

export const instant = false

interface GroupPageProps {
    params: Promise<{ groupId: string }>
    searchParams: Promise<{ paymentReturn?: string }>
}

export default function CabinetGroupPage(props: GroupPageProps) {
    return (
        <Suspense>
            <GroupRoute {...props} />
        </Suspense>
    )
}

async function GroupRoute({ params, searchParams }: GroupPageProps) {
    const [locale, { groupId }, search] = await Promise.all([getLocale(), params, searchParams])
    const labels = getMessages(locale).cabinet
    const returnPath = localizedPath(
        `/cabinet/event-registrations/${encodeURIComponent(groupId)}${search.paymentReturn === '1' ? '?paymentReturn=1' : ''}`,
        locale,
    )
    const result = await readCabinetRoute(
        locale,
        returnPath,
        async (cabinet) => {
            const result = await cabinet.getEventRegistration(locale, groupId)

            if (result.data) {
                parseDetail(result.data, 'event', groupId)
            }
            return result
        },
        'registration_group_not_found',
    )
    return (
        <CabinetRouteShell
            locale={locale}
            ownerUserId={result.ownerUserId}
            returnPath={returnPath}
            title={labels.registration}
            header={result.status !== 'ready' ? <CabinetPlaceHeader locale={locale} /> : undefined}
            retryServerReadOnFocus={result.status !== 'ready'}
            showNavigation={false}
            showSignOut={false}
            showTitle={result.status !== 'ready'}
        >
            {result.status === 'ready' ? (
                <QuerySnapshot
                    queryKey={participantKeys.detail(result.ownerUserId, 'event', locale, groupId)}
                    data={result.data}
                >
                    <CabinetDetailReader
                        paymentReturn={search.paymentReturn === '1'}
                        kind="event"
                        locale={locale}
                        resourceId={groupId}
                    />
                </QuerySnapshot>
            ) : (
                <CabinetReadError locale={locale} status={result.status} />
            )}
        </CabinetRouteShell>
    )
}
