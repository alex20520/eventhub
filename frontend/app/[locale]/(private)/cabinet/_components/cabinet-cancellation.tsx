'use client'

import type { CancellationProps } from '#/modules/registration/cancellation/dialog'

import { CabinetCancellation as SharedCancellation } from '#/modules/registration/cancellation/dialog'
import { CabinetEvent } from '@/[locale]/(private)/cabinet/_components/cabinet-event'

export function CabinetCancellation(props: CancellationProps) {
    return (
        <SharedCancellation
            {...props}
            renderDetails={(item) => <CabinetEvent item={item} locale={props.locale} />}
        />
    )
}
