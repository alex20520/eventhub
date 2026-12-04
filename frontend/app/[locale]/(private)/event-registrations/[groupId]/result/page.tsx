import { redirect } from 'next/navigation'
import { Suspense } from 'react'

import { getLocale } from '#/i18n/locale'
import { localizedPath } from '#/i18n/paths'

export const instant = false

export default function PaymentResultPage(props: { params: Promise<{ groupId: string }> }) {
    return (
        <Suspense>
            <ReturnToRegistration {...props} />
        </Suspense>
    )
}

async function ReturnToRegistration({ params }: { params: Promise<{ groupId: string }> }) {
    const [locale, { groupId }] = await Promise.all([getLocale(), params])
    return redirect(
        localizedPath(`/cabinet/event-registrations/${encodeURIComponent(groupId)}`, locale) +
            '?paymentReturn=1',
    )
}
