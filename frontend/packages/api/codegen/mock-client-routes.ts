// ВНИМАНИЕ: файл сгенерирован generate-mock-routes. Не редактируйте вручную.
import type { MockRoute } from '../mock-client'

import {
    fakeCreateGroupPaymentResponse200,
    fakeCreateRegistrationGroupResponse200,
    fakeCreateSessionResponse201,
    fakeGetEventResponse200,
    fakeGetGroupPaymentStatusResponse200,
    fakeGetMyRegistrationGroupResponse200,
    fakeGetMyRegistrationResponse200,
    fakeGetSessionResponse200,
    fakeListEventsResponse200,
    fakeListMyRegistrationsResponse200,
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
        pattern: /^\/api\/v1\/registration-groups\/[^/]+\/payment-status$/,
        operationId: 'getGroupPaymentStatus',
        tag: 'Payments',
        create: fakeGetGroupPaymentStatusResponse200,
    },
    {
        method: 'POST',
        pattern: /^\/api\/v1\/registration-groups\/[^/]+\/payments$/,
        operationId: 'createGroupPayment',
        tag: 'Payments',
        create: fakeCreateGroupPaymentResponse200,
    },
    {
        method: 'GET',
        pattern: /^\/api\/v1\/[^/]+\/me\/registrations$/,
        operationId: 'listMyRegistrations',
        tag: 'Registrations',
        create: fakeListMyRegistrationsResponse200,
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
        pattern: /^\/api\/v1\/[^/]+\/me\/registrations\/[^/]+$/,
        operationId: 'getMyRegistration',
        tag: 'Registrations',
        create: fakeGetMyRegistrationResponse200,
    },
    {
        method: 'GET',
        pattern: /^\/api\/v1\/[^/]+\/me\/registration-groups\/[^/]+$/,
        operationId: 'getMyRegistrationGroup',
        tag: 'Registrations',
        create: fakeGetMyRegistrationGroupResponse200,
    },
    {
        method: 'GET',
        pattern: /^\/api\/v1\/[^/]+\/events\/[^/]+$/,
        operationId: 'getEvent',
        tag: 'Events',
        create: fakeGetEventResponse200,
    },
] satisfies MockRoute[]
