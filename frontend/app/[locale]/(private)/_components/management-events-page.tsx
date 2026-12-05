import type { ManagementEvents } from '@repo/api'

import { TypographyPreset } from '@repo/core/typography'
import { redirect } from 'next/navigation'
import { Suspense } from 'react'

import { QuerySnapshot } from '#/components/providers/query-provider/query-snapshot'
import { serverEnvironment } from '#/env/server'
import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { managementPage } from '#/modules/management/participant-query'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { ManagementEventsReader } from '@/[locale]/(private)/_components/management-events-reader'
import { readCabinetRoute } from '@/[locale]/(private)/cabinet/_components/cabinet-read'
import { CabinetRouteShell } from '@/[locale]/(private)/cabinet/_components/cabinet-route'

export interface ManagementPageProps {
    searchParams: Promise<Record<string, string | string[] | undefined>>
}

type Props = ManagementPageProps & { scope: 'admin' | 'organizer' }

export async function ManagementEventsPage(props: Props) {
    const locale = await getLocale()
    return (
        <Suspense
            fallback={
                <TypographyPreset as="p" preset="body" role="status">
                    {getMessages(locale).auth.checkingSession}
                </TypographyPreset>
            }
        >
            <EventList {...props} />
        </Suspense>
    )
}

async function EventList({ scope, searchParams }: Props) {
    const [locale, search] = await Promise.all([getLocale(), searchParams])
    const raw = search.page
    const base = localizedPath(`/${scope}`, locale)
    const page = managementPage(raw)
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
    const emptySnapshot = result.status === 'unavailable' ? null : undefined
    return (
        <CabinetRouteShell
            locale={locale}
            ownerUserId={result.ownerUserId}
            title={title}
            returnPath={returnPath}
            showTitle={false}
            showNavigation={false}
            recheckAccessOnRestore
        >
            <QuerySnapshot
                queryKey={participantKeys.managementEvents(
                    result.ownerUserId ?? '',
                    scope,
                    locale,
                    page,
                )}
                data={result.status === 'ready' ? result.data : emptySnapshot}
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
