import type { RegistrationCreateRequest, RegistrationResponse } from '@repo/api'

import { afterEach, beforeEach, expect, it, vi } from 'vitest'

import { participantOperationContextKey } from '#/modules/participant-session/operation-context'
import {
    parseRegistrationOperationContext,
    readRegistrationOperationContext,
    saveAcceptedRegistrationOperation,
    saveRegistrationOperationContext,
} from '#/modules/registration/registration-operation'

const body: RegistrationCreateRequest = {
    eventId: 'event-42',
    participants: [{ name: 'First', email: 'first@example.org' }],
}
const key = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'
const accepted: RegistrationResponse = {
    groupId: 'group-42',
    eventId: 'event-42',
    amountMinor: 0,
    holdExpiresAt: null,
    seats: [
        {
            registrationId: 'seat-42',
            participantName: 'First',
            status: 'confirmed',
            amountMinor: 0,
            currency: null,
        },
    ],
}

const storage = {
    data: new Map<string, string>(),
    getItem(storageKey: string) {
        return this.data.get(storageKey) ?? null
    },
    removeItem(storageKey: string) {
        this.data.delete(storageKey)
    },
    setItem(storageKey: string, value: string) {
        this.data.set(storageKey, value)
    },
}

beforeEach(() => {
    storage.data.clear()
    vi.stubGlobal('sessionStorage', storage)
})

afterEach(() => {
    storage.data.clear()
    vi.restoreAllMocks()
})

it.each([
    null,
    [],
    {},
    { version: 2 },
    {
        version: 1,
        status: 'pending',
        ownerUserId: 'owner',
        eventId: 'event-42',
        key: 'not-a-uuid',
        body,
    },
    {
        version: 1,
        status: 'pending',
        ownerUserId: 'owner',
        eventId: 'event-other',
        key,
        body,
    },
    {
        version: 1,
        status: 'pending',
        ownerUserId: 'owner',
        eventId: 'event-42',
        key,
        body: { ...body, participants: [] },
    },
])('rejects untrusted operation context %#', (value) => {
    expect(parseRegistrationOperationContext(value)).toBeNull()
})

it('removes malformed storage instead of exposing it to a protected screen', () => {
    storage.setItem(participantOperationContextKey, '{bad json')

    expect(readRegistrationOperationContext()).toBeNull()
    expect(storage.getItem(participantOperationContextKey)).toBeNull()
})

it('preserves the original body and key in a valid pending context', () => {
    expect(
        saveRegistrationOperationContext({
            version: 1,
            status: 'pending',
            ownerUserId: 'owner',
            eventId: body.eventId,
            key,
            body,
        }),
    ).toBe(true)

    expect(readRegistrationOperationContext()).toStrictEqual({
        version: 1,
        status: 'pending',
        ownerUserId: 'owner',
        eventId: 'event-42',
        key,
        body,
    })
})

it('replaces a pending body with an accepted context containing no participant PII', () => {
    saveRegistrationOperationContext({
        version: 1,
        status: 'pending',
        ownerUserId: 'owner',
        eventId: body.eventId,
        key,
        body,
    })

    expect(saveAcceptedRegistrationOperation('owner', body, key, accepted)).toBe(true)
    const raw = storage.getItem(participantOperationContextKey)

    expect(raw).not.toContain('First')
    expect(raw).not.toContain('first@example.org')
    const saved: unknown = JSON.parse(raw!)
    expect(saved).toStrictEqual({
        version: 1,
        status: 'accepted',
        ownerUserId: 'owner',
        eventId: 'event-42',
        key,
        groupId: 'group-42',
    })
})

it('removes the pending body when accepted replacement fails', () => {
    saveRegistrationOperationContext({
        version: 1,
        status: 'pending',
        ownerUserId: 'owner',
        eventId: body.eventId,
        key,
        body,
    })
    vi.spyOn(storage, 'setItem').mockImplementation(() => {
        throw new Error('write blocked')
    })

    expect(saveAcceptedRegistrationOperation('owner', body, key, accepted)).toBe(false)
    expect(storage.getItem(participantOperationContextKey)).toBeNull()
})
