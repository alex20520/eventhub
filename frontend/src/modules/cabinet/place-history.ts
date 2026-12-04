import type { MyRegistrationItem } from '@repo/api'

export interface PlaceHistoryFact {
    amount?: { amountMinor: number | string; currency: string }
    dateTime: string
    id: string
    kind: 'accounted' | 'cancelled' | 'captured' | 'created'
}

export function placeHistory(item: MyRegistrationItem): PlaceHistoryFact[] {
    const facts: PlaceHistoryFact[] = [{ id: 'created', dateTime: item.createdAt, kind: 'created' }]

    if (item.cancellation) {
        facts.push({ id: 'cancelled', dateTime: item.cancellation.cancelledAt, kind: 'cancelled' })
    }

    for (const payment of item.payment ?? []) {
        for (const [kind, dateTime] of [
            ['captured', payment.capturedAt],
            ['accounted', payment.accountedAt],
        ] as const) {
            if (dateTime !== null) {
                facts.push({ id: `${payment.paymentId}:${kind}`, dateTime, kind, amount: payment })
            }
        }
    }

    return facts.sort((a, b) => Date.parse(b.dateTime) - Date.parse(a.dateTime))
}
