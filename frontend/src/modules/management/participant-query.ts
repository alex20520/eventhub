import type { ManagementParticipants } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { localizedPath } from '#/i18n/paths'

export const statuses = ['confirmed', 'pending_payment', 'expired', 'cancelled'] as const
export type Scope = 'admin' | 'organizer'
export type ParticipantsSnapshot = 'forbidden' | 'missing' | ManagementParticipants

export function managementPage(raw: unknown) {
    return typeof raw === 'string' && /^[1-9]\d*$/.test(raw) && Number(raw) <= 2_147_483_647
        ? Number(raw)
        : 1
}

export function selectedStatus(raw: unknown) {
    if (raw === 'all') {
        return 'all'
    }

    if (raw === undefined) {
        return 'confirmed'
    }

    if (typeof raw !== 'string') {
        return null
    }

    const values = raw.split(',')
    const selected = statuses.filter((status) => values.includes(status))
    return values.every((value) => selected.some((status) => status === value))
        ? selected.join(',')
        : null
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

export function registrationCardHref(
    locale: Locale,
    id: string,
    listPage: number,
    status: string,
    page = 1,
) {
    const search = new URLSearchParams()

    if (page !== 1) {
        search.set('page', String(page))
    }

    if (listPage !== 1) {
        search.set('listPage', String(listPage))
    }

    if (status !== 'confirmed') {
        search.set('status', status)
    }
    return localizedPath(
        `/admin/registrations/${encodeURIComponent(id)}${search.size > 0 ? `?${search}` : ''}`,
        locale,
    )
}
