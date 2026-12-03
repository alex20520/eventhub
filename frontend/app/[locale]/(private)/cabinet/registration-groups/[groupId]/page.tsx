import { Suspense } from 'react'

import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { CabinetDetailReader } from '@/[locale]/(private)/cabinet/_components/cabinet-detail-reader'
import { readCabinetRoute } from '@/[locale]/(private)/cabinet/_components/cabinet-read'
import {
    CabinetReadError,
    CabinetRouteShell,
} from '@/[locale]/(private)/cabinet/_components/cabinet-route'

export const instant = false

interface GroupPageProps {
    params: Promise<{ groupId: string }>
}

export default function CabinetGroupPage(props: GroupPageProps) {
    return (
        <Suspense>
            <GroupRoute {...props} />
        </Suspense>
    )
}

async function GroupRoute({ params }: GroupPageProps) {
    const [locale, { groupId }] = await Promise.all([getLocale(), params])
    const labels = getMessages(locale).cabinet
    const returnPath = localizedPath(
        `/cabinet/registration-groups/${encodeURIComponent(groupId)}`,
        locale,
    )
    const result = await readCabinetRoute(
        locale,
        returnPath,
        async (cabinet) => cabinet.getRegistrationGroup(locale, groupId),
        'registration_group_not_found',
    )
    return (
        <CabinetRouteShell
            locale={locale}
            ownerUserId={result.ownerUserId}
            returnPath={returnPath}
            title={labels.group}
        >
            {result.status === 'ready' ? (
                <CabinetDetailReader
                    kind="group"
                    initialData={result.data}
                    locale={locale}
                    resourceId={groupId}
                />
            ) : (
                <CabinetReadError locale={locale} status={result.status} />
            )}
        </CabinetRouteShell>
    )
}
