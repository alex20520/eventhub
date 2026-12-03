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

interface RegistrationPageProps {
    params: Promise<{ registrationId: string }>
}

export default function CabinetRegistrationPage(props: RegistrationPageProps) {
    return (
        <Suspense>
            <RegistrationRoute {...props} />
        </Suspense>
    )
}

async function RegistrationRoute({ params }: RegistrationPageProps) {
    const [locale, { registrationId }] = await Promise.all([getLocale(), params])
    const labels = getMessages(locale).cabinet
    const returnPath = localizedPath(
        `/cabinet/registrations/${encodeURIComponent(registrationId)}`,
        locale,
    )
    const result = await readCabinetRoute(
        locale,
        returnPath,
        async (cabinet) => cabinet.getRegistration(locale, registrationId),
        'registration_not_found',
    )
    return (
        <CabinetRouteShell
            locale={locale}
            ownerUserId={result.ownerUserId}
            returnPath={returnPath}
            title={labels.registration}
        >
            {result.status === 'unavailable' ? (
                <CabinetReadError locale={locale} status={result.status} />
            ) : (
                <CabinetDetailReader
                    kind="place"
                    initialData={result.status === 'ready' ? result.data : undefined}
                    locale={locale}
                    resourceId={registrationId}
                />
            )}
        </CabinetRouteShell>
    )
}
