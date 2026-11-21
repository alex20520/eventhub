// ВНИМАНИЕ: файл сгенерирован generate-mock-routes. Не редактируйте вручную.
import type { MockRoute } from '../mock-client'

import { fakeGetEventResponse200 } from './mocks'

export const mockRoutes = [
    {
        method: 'GET',
        pattern: /^\/api\/v1\/events\/[^/]+$/,
        operationId: 'getEvent',
        tag: 'Events',
        create: fakeGetEventResponse200,
    },
] satisfies MockRoute[]
