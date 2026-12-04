import type { ManagementParticipants } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { localizedPath } from '#/i18n/paths'

export const statuses = ['confirmed', 'pending_payment', 'expired', 'cancelled'] as const
export type Scope = 'admin' | 'organizer'
export type ParticipantsSnapshot = 'forbidden' | 'missing' | ManagementParticipants

export function selectedStatus(raw: unknown) {
    if (raw === 'all') {
        return 'all'
    }

    if (typeof raw !== 'string') {
        return 'confirmed'
    }

    const values = raw.split(',')
    const selected = statuses.filter((status) => values.includes(status))
    return values.every((value) => selected.some((status) => status === value))
        ? selected.join(',')
        : 'confirmed'
}

export function participantHref(
    scope: Scope,
    locale: Locale,
    eventId: string,
    page: number,
    status: string,
) {
    const search = new URLSearchParams()

    if (status !== 'confirmed') {
        search.set('status', status)
    }

    if (page !== 1) {
        search.set('page', String(page))
    }
    return (
        localizedPath(`/${scope}/events/${encodeURIComponent(eventId)}/participants`, locale) +
        (search.size > 0 ? `?${search}` : '')
    )
}
