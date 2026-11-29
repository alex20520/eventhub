// ВНИМАНИЕ: файл сгенерирован generate-mock-routes. Не редактируйте вручную.
import type { MockRoute } from '../mock-client'

import {
    fakeCreateRegistrationGroupResponse200,
    fakeCreateSessionResponse201,
    fakeGetEventResponse200,
    fakeGetSessionResponse200,
    fakeListEventsResponse200,
} from './mocks'

export const mockRoutes = [
    {
        method: 'POST',
        pattern: /^\/api\/v1\/auth\/email-codes$/,
        operationId: 'requestEmailCode',
        tag: 'Identity',
        status: 202,
    },
    {
        method: 'POST',
        pattern: /^\/api\/v1\/auth\/sessions$/,
        operationId: 'createSession',
        tag: 'Identity',
        status: 201,
        create: fakeCreateSessionResponse201,
    },
    {
        method: 'POST',
        pattern: /^\/api\/v1\/registrations$/,
        operationId: 'createRegistrationGroup',
        tag: 'Registrations',
        create: fakeCreateRegistrationGroupResponse200,
    },
    {
        method: 'GET',
        pattern: /^\/api\/v1\/auth\/session$/,
        operationId: 'getSession',
        tag: 'Identity',
        create: fakeGetSessionResponse200,
    },
    {
        method: 'DELETE',
        pattern: /^\/api\/v1\/auth\/session$/,
        operationId: 'revokeSession',
        tag: 'Identity',
        status: 204,
    },
    {
        method: 'GET',
        pattern: /^\/api\/v1\/[^/]+\/events$/,
        operationId: 'listEvents',
        tag: 'Events',
        create: fakeListEventsResponse200,
    },
    {
        method: 'GET',
        pattern: /^\/api\/v1\/[^/]+\/events\/[^/]+$/,
        operationId: 'getEvent',
        tag: 'Events',
        create: fakeGetEventResponse200,
    },
] satisfies MockRoute[]
