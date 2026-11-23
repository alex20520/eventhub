// ВНИМАНИЕ: файл сгенерирован из OpenAPI/Kubb. Не редактируйте вручную.

import type { FactoryOptions } from '../factory-options'
export {
    fakeCreateSessionBody,
    fakeCreateSessionStatus201,
    fakeCreateSessionStatus401,
    fakeCreateSessionStatus422,
    fakeEventResponse,
    fakeEventSpeakerView,
    fakeEventVenueView,
    fakeEventView,
    fakeGetEventPath,
    fakeGetEventStatus200,
    fakeGetEventStatus404,
    fakeGetSessionStatus200,
    fakeGetSessionStatus401,
    fakeIdentityError,
    fakeLegacyEventNotFound,
    fakeRequestEmailCodeBody,
    fakeRequestEmailCodeStatus202,
    fakeRequestEmailCodeStatus422,
    fakeRequestEmailCodeStatus429,
    fakeRevokeSessionStatus204,
    fakeRevokeSessionStatus401,
} from './faker'
export type { FactoryOptions as Options } from '../factory-options'
import { fakeGetEventPath } from './faker'
export function fakeGetEventRequest(options: FactoryOptions = {}) {
    return { path: fakeGetEventPath(options) }
}
export { fakeGetEventStatus200 as fakeGetEventResponse200 } from './faker'
export { fakeGetEventStatus404 as fakeGetEventResponse404 } from './faker'
import { fakeRequestEmailCodeBody } from './faker'
export function fakeRequestEmailCodeRequest(options: FactoryOptions = {}) {
    return { body: fakeRequestEmailCodeBody(options) }
}
export { fakeRequestEmailCodeStatus422 as fakeRequestEmailCodeResponse422 } from './faker'
export { fakeRequestEmailCodeStatus429 as fakeRequestEmailCodeResponse429 } from './faker'
import { fakeCreateSessionBody } from './faker'
export function fakeCreateSessionRequest(options: FactoryOptions = {}) {
    return { body: fakeCreateSessionBody(options) }
}
export { fakeCreateSessionStatus201 as fakeCreateSessionResponse201 } from './faker'
export { fakeCreateSessionStatus401 as fakeCreateSessionResponse401 } from './faker'
export { fakeCreateSessionStatus422 as fakeCreateSessionResponse422 } from './faker'
export function fakeGetSessionRequest(_options: FactoryOptions = {}) {
    return {}
}
export { fakeGetSessionStatus200 as fakeGetSessionResponse200 } from './faker'
export { fakeGetSessionStatus401 as fakeGetSessionResponse401 } from './faker'
export function fakeRevokeSessionRequest(_options: FactoryOptions = {}) {
    return {}
}
export { fakeRevokeSessionStatus401 as fakeRevokeSessionResponse401 } from './faker'
