import type { EmployeeOccupancySummary } from '@repo/api'

import { TypographyPreset } from '@repo/core/typography'
import { Suspense } from 'react'

import { QuerySnapshot } from '#/components/providers/query-provider/query-snapshot'
import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { EmployeeSummaryReader } from '#/modules/management/employee-summary-reader'
import { occupancySummaryHref } from '#/modules/management/occupancy-summary-href'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { readCabinetRoute } from '@/[locale]/(private)/cabinet/_components/cabinet-read'
import { CabinetRouteShell } from '@/[locale]/(private)/cabinet/_components/cabinet-route'

export const metadata = { robots: { index: false, follow: false } }
export const instant = false

interface Props {
    params: Promise<{ eventId: string }>
}

export default async function Page(props: Props) {
    const locale = await getLocale()
    return (
        <Suspense
            fallback={
                <TypographyPreset as="p" preset="body" role="status">
                    {getMessages(locale).auth.checkingSession}
                </TypographyPreset>
            }
        >
            <OccupancySummaryRoute {...props} />
        </Suspense>
    )
}

async function OccupancySummaryRoute({ params }: Props) {
    const [{ eventId }, locale] = await Promise.all([params, getLocale()])
    const labels = getMessages(locale).management
    const returnPath = occupancySummaryHref(locale, eventId)
    const result = await readCabinetRoute<EmployeeOccupancySummary>(
        locale,
        returnPath,
        async (cabinet) => cabinet.getEmployeeOccupancySummary(eventId),
        ['feature_not_available', 'feature_access_denied', 'event_not_found'],
    )
    return (
        <CabinetRouteShell
            locale={locale}
            ownerUserId={result.ownerUserId}
            title={labels.occupancySummary}
            returnPath={returnPath}
            showTitle={false}
            recheckAccessOnRestore
        >
            <QuerySnapshot
                queryKey={participantKeys.employeeSummary(result.ownerUserId ?? '', eventId)}
                data={result.status === 'ready' ? result.data : result.code}
            >
                <EmployeeSummaryReader eventId={eventId} locale={locale} />
            </QuerySnapshot>
        </CabinetRouteShell>
    )
}
