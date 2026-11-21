// ВНИМАНИЕ: файл сгенерирован из OpenAPI/Kubb. Не редактируйте вручную.

import type { FactoryOptions } from '../factory-options'
export {
    fakeEventResponse,
    fakeEventView,
    fakeGetEventPath,
    fakeGetEventStatus200,
    fakeGetEventStatus404,
    fakeLegacyEventNotFound,
} from './faker'
export type { FactoryOptions as Options } from '../factory-options'
import { fakeGetEventPath } from './faker'
export function fakeGetEventRequest(options: FactoryOptions = {}) {
    return { path: fakeGetEventPath(options) }
}
export { fakeGetEventStatus200 as fakeGetEventResponse200 } from './faker'
export { fakeGetEventStatus404 as fakeGetEventResponse404 } from './faker'
