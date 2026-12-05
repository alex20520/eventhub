// ВНИМАНИЕ: файл сгенерирован из OpenAPI/Kubb. Не редактируйте вручную.

import type { FactoryOptions } from '../factory-options'
export {
    fakeCabinetEventCounts,
    fakeCabinetEventsInputDto,
    fakeCabinetEventsResponse,
    fakeCabinetProfile,
    fakeCancelRegistrationHeaders,
    fakeCancelRegistrationPath,
    fakeCancelRegistrationResponse2,
    fakeCancelRegistrationStatus200,
    fakeCancelRegistrationStatus401,
    fakeCancelRegistrationStatus404,
    fakeCancelRegistrationStatus409,
    fakeCancelRegistrationStatus422,
    fakeCancellationConsequence,
    fakeCancellationFinancial,
    fakeCancellationPayment,
    fakeCancellationRefund,
    fakeCreateGroupPaymentBody,
    fakeCreateGroupPaymentHeaders,
    fakeCreateGroupPaymentInputDto,
    fakeCreateGroupPaymentPath,
    fakeCreateGroupPaymentStatus200,
    fakeCreateGroupPaymentStatus201,
    fakeCreateGroupPaymentStatus202,
    fakeCreateGroupPaymentStatus401,
    fakeCreateGroupPaymentStatus404,
    fakeCreateGroupPaymentStatus409,
    fakeCreateGroupPaymentStatus422,
    fakeCreateRegistrationGroupBody,
    fakeCreateRegistrationGroupHeaders,
    fakeCreateRegistrationGroupStatus200,
    fakeCreateRegistrationGroupStatus201,
    fakeCreateRegistrationGroupStatus401,
    fakeCreateRegistrationGroupStatus404,
    fakeCreateRegistrationGroupStatus409,
    fakeCreateRegistrationGroupStatus422,
    fakeCreateRegistrationGroupStatus429,
    fakeCreateRegistrationInputDto,
    fakeCreateSessionBody,
    fakeCreateSessionStatus201,
    fakeCreateSessionStatus401,
    fakeCreateSessionStatus422,
    fakeEmployeeOccupancySummary,
    fakeErrorResponse,
    fakeEventAvailability,
    fakeEventCatalogFilters,
    fakeEventCatalogInputDto,
    fakeEventCatalogItem,
    fakeEventCatalogPagination,
    fakeEventCatalogResponse,
    fakeEventClassification,
    fakeEventResponse,
    fakeEventSpeakerView,
    fakeEventUnpublished,
    fakeEventVenueView,
    fakeEventView,
    fakeExportAdminParticipantsPath,
    fakeExportAdminParticipantsQuery,
    fakeExportAdminParticipantsStatus200,
    fakeExportAdminParticipantsStatus401,
    fakeExportAdminParticipantsStatus403,
    fakeExportAdminParticipantsStatus404,
    fakeExportAdminParticipantsStatus409,
    fakeExportAdminParticipantsStatus422,
    fakeExportAdminParticipantsStatus429,
    fakeExportAdminParticipantsStatus503,
    fakeExportOrganizerParticipantsPath,
    fakeExportOrganizerParticipantsQuery,
    fakeExportOrganizerParticipantsStatus200,
    fakeExportOrganizerParticipantsStatus401,
    fakeExportOrganizerParticipantsStatus403,
    fakeExportOrganizerParticipantsStatus404,
    fakeExportOrganizerParticipantsStatus409,
    fakeExportOrganizerParticipantsStatus422,
    fakeExportOrganizerParticipantsStatus429,
    fakeExportOrganizerParticipantsStatus503,
    fakeGetEmployeeOccupancySummaryPath,
    fakeGetEmployeeOccupancySummaryStatus200,
    fakeGetEmployeeOccupancySummaryStatus401,
    fakeGetEmployeeOccupancySummaryStatus403,
    fakeGetEmployeeOccupancySummaryStatus404,
    fakeGetEventPath,
    fakeGetEventStatus200,
    fakeGetEventStatus401,
    fakeGetEventStatus404,
    fakeGetGroupPaymentStatusPath,
    fakeGetGroupPaymentStatusStatus200,
    fakeGetGroupPaymentStatusStatus401,
    fakeGetGroupPaymentStatusStatus404,
    fakeGetMyActiveEventRegistrationPath,
    fakeGetMyActiveEventRegistrationStatus200,
    fakeGetMyActiveEventRegistrationStatus401,
    fakeGetMyEventRegistrationPath,
    fakeGetMyEventRegistrationStatus200,
    fakeGetMyEventRegistrationStatus401,
    fakeGetMyEventRegistrationStatus404,
    fakeGetMyRegistrationGroupPath,
    fakeGetMyRegistrationGroupStatus200,
    fakeGetMyRegistrationGroupStatus401,
    fakeGetMyRegistrationGroupStatus404,
    fakeGetMyRegistrationPath,
    fakeGetMyRegistrationStatus200,
    fakeGetMyRegistrationStatus401,
    fakeGetMyRegistrationStatus404,
    fakeGetRegistrationHistoryPath,
    fakeGetRegistrationHistoryQuery,
    fakeGetRegistrationHistoryStatus200,
    fakeGetRegistrationHistoryStatus401,
    fakeGetRegistrationHistoryStatus403,
    fakeGetRegistrationHistoryStatus404,
    fakeGetRegistrationHistoryStatus422,
    fakeGetSessionStatus200,
    fakeGetSessionStatus401,
    fakeGroupPaymentRequest,
    fakeGroupPaymentResponse,
    fakeGroupPaymentStatusOffer,
    fakeGroupPaymentStatusPayment,
    fakeGroupPaymentStatusResponse,
    fakeGroupPaymentStatusSeat,
    fakeIdentityError,
    fakeLegacyEventNotFound,
    fakeListAdminEventsQuery,
    fakeListAdminEventsStatus200,
    fakeListAdminEventsStatus401,
    fakeListAdminEventsStatus403,
    fakeListAdminEventsStatus422,
    fakeListAdminParticipantsPath,
    fakeListAdminParticipantsQuery,
    fakeListAdminParticipantsStatus200,
    fakeListAdminParticipantsStatus401,
    fakeListAdminParticipantsStatus403,
    fakeListAdminParticipantsStatus404,
    fakeListAdminParticipantsStatus422,
    fakeListCabinetEventsPath,
    fakeListCabinetEventsQuery,
    fakeListCabinetEventsStatus200,
    fakeListCabinetEventsStatus401,
    fakeListCabinetEventsStatus422,
    fakeListEventsPath,
    fakeListEventsQuery,
    fakeListEventsStatus200,
    fakeListEventsStatus422,
    fakeListMyRegistrationsPath,
    fakeListMyRegistrationsQuery,
    fakeListMyRegistrationsStatus200,
    fakeListMyRegistrationsStatus401,
    fakeListMyRegistrationsStatus422,
    fakeListOrganizerEventsQuery,
    fakeListOrganizerEventsStatus200,
    fakeListOrganizerEventsStatus401,
    fakeListOrganizerEventsStatus403,
    fakeListOrganizerEventsStatus422,
    fakeListOrganizerParticipantsPath,
    fakeListOrganizerParticipantsQuery,
    fakeListOrganizerParticipantsStatus200,
    fakeListOrganizerParticipantsStatus401,
    fakeListOrganizerParticipantsStatus403,
    fakeListOrganizerParticipantsStatus404,
    fakeListOrganizerParticipantsStatus422,
    fakeManagementEvent,
    fakeManagementEvents,
    fakeManagementParticipants,
    fakeMyActiveEventRegistration,
    fakeMyActiveEventRegistrationResponse,
    fakeMyRegistrationEvent,
    fakeMyRegistrationGroup,
    fakeMyRegistrationGroupResponse,
    fakeMyRegistrationGroupSeat,
    fakeMyRegistrationItem,
    fakeMyRegistrationParticipant,
    fakeMyRegistrationReschedule,
    fakeMyRegistrationResponse,
    fakeMyRegistrationsInputDto,
    fakeMyRegistrationsPagination,
    fakeMyRegistrationsResponse,
    fakeProgrammeItem,
    fakeRegistrationActions,
    fakeRegistrationCancelAction,
    fakeRegistrationCancellation,
    fakeRegistrationCreateRequest,
    fakeRegistrationHistoryPage,
    fakeRegistrationParticipantRequest,
    fakeRegistrationPayAction,
    fakeRegistrationResponse,
    fakeRegistrationSeatView,
    fakeRequestEmailCodeBody,
    fakeRequestEmailCodeStatus202,
    fakeRequestEmailCodeStatus422,
    fakeRequestEmailCodeStatus429,
    fakeRevokeSessionStatus204,
    fakeRevokeSessionStatus401,
} from './faker'
export type { FactoryOptions as Options } from '../factory-options'
import { fakeGetEmployeeOccupancySummaryPath } from './faker'
export function fakeGetEmployeeOccupancySummaryRequest(options: FactoryOptions = {}) {
    return { path: fakeGetEmployeeOccupancySummaryPath(options) }
}
export { fakeGetEmployeeOccupancySummaryStatus200 as fakeGetEmployeeOccupancySummaryResponse200 } from './faker'
export { fakeGetEmployeeOccupancySummaryStatus401 as fakeGetEmployeeOccupancySummaryResponse401 } from './faker'
export { fakeGetEmployeeOccupancySummaryStatus403 as fakeGetEmployeeOccupancySummaryResponse403 } from './faker'
export { fakeGetEmployeeOccupancySummaryStatus404 as fakeGetEmployeeOccupancySummaryResponse404 } from './faker'
import { fakeListEventsPath, fakeListEventsQuery } from './faker'
export function fakeListEventsRequest(options: FactoryOptions = {}) {
    return { path: fakeListEventsPath(options), query: fakeListEventsQuery(options) }
}
export { fakeListEventsStatus200 as fakeListEventsResponse200 } from './faker'
export { fakeListEventsStatus422 as fakeListEventsResponse422 } from './faker'
import { fakeGetEventPath } from './faker'
export function fakeGetEventRequest(options: FactoryOptions = {}) {
    return { path: fakeGetEventPath(options) }
}
export { fakeGetEventStatus200 as fakeGetEventResponse200 } from './faker'
export { fakeGetEventStatus401 as fakeGetEventResponse401 } from './faker'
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
import { fakeListOrganizerEventsQuery } from './faker'
export function fakeListOrganizerEventsRequest(options: FactoryOptions = {}) {
    return { query: fakeListOrganizerEventsQuery(options) }
}
export { fakeListOrganizerEventsStatus200 as fakeListOrganizerEventsResponse200 } from './faker'
export { fakeListOrganizerEventsStatus401 as fakeListOrganizerEventsResponse401 } from './faker'
export { fakeListOrganizerEventsStatus403 as fakeListOrganizerEventsResponse403 } from './faker'
export { fakeListOrganizerEventsStatus422 as fakeListOrganizerEventsResponse422 } from './faker'
import { fakeListAdminEventsQuery } from './faker'
export function fakeListAdminEventsRequest(options: FactoryOptions = {}) {
    return { query: fakeListAdminEventsQuery(options) }
}
export { fakeListAdminEventsStatus200 as fakeListAdminEventsResponse200 } from './faker'
export { fakeListAdminEventsStatus401 as fakeListAdminEventsResponse401 } from './faker'
export { fakeListAdminEventsStatus403 as fakeListAdminEventsResponse403 } from './faker'
export { fakeListAdminEventsStatus422 as fakeListAdminEventsResponse422 } from './faker'
import { fakeListOrganizerParticipantsPath, fakeListOrganizerParticipantsQuery } from './faker'
export function fakeListOrganizerParticipantsRequest(options: FactoryOptions = {}) {
    return {
        path: fakeListOrganizerParticipantsPath(options),
        query: fakeListOrganizerParticipantsQuery(options),
    }
}
export { fakeListOrganizerParticipantsStatus200 as fakeListOrganizerParticipantsResponse200 } from './faker'
export { fakeListOrganizerParticipantsStatus401 as fakeListOrganizerParticipantsResponse401 } from './faker'
export { fakeListOrganizerParticipantsStatus403 as fakeListOrganizerParticipantsResponse403 } from './faker'
export { fakeListOrganizerParticipantsStatus404 as fakeListOrganizerParticipantsResponse404 } from './faker'
export { fakeListOrganizerParticipantsStatus422 as fakeListOrganizerParticipantsResponse422 } from './faker'
import { fakeListAdminParticipantsPath, fakeListAdminParticipantsQuery } from './faker'
export function fakeListAdminParticipantsRequest(options: FactoryOptions = {}) {
    return {
        path: fakeListAdminParticipantsPath(options),
        query: fakeListAdminParticipantsQuery(options),
    }
}
export { fakeListAdminParticipantsStatus200 as fakeListAdminParticipantsResponse200 } from './faker'
export { fakeListAdminParticipantsStatus401 as fakeListAdminParticipantsResponse401 } from './faker'
export { fakeListAdminParticipantsStatus403 as fakeListAdminParticipantsResponse403 } from './faker'
export { fakeListAdminParticipantsStatus404 as fakeListAdminParticipantsResponse404 } from './faker'
export { fakeListAdminParticipantsStatus422 as fakeListAdminParticipantsResponse422 } from './faker'
import { fakeExportOrganizerParticipantsPath, fakeExportOrganizerParticipantsQuery } from './faker'
export function fakeExportOrganizerParticipantsRequest(options: FactoryOptions = {}) {
    return {
        path: fakeExportOrganizerParticipantsPath(options),
        query: fakeExportOrganizerParticipantsQuery(options),
    }
}
export { fakeExportOrganizerParticipantsStatus200 as fakeExportOrganizerParticipantsResponse200 } from './faker'
export { fakeExportOrganizerParticipantsStatus401 as fakeExportOrganizerParticipantsResponse401 } from './faker'
export { fakeExportOrganizerParticipantsStatus403 as fakeExportOrganizerParticipantsResponse403 } from './faker'
export { fakeExportOrganizerParticipantsStatus404 as fakeExportOrganizerParticipantsResponse404 } from './faker'
export { fakeExportOrganizerParticipantsStatus409 as fakeExportOrganizerParticipantsResponse409 } from './faker'
export { fakeExportOrganizerParticipantsStatus422 as fakeExportOrganizerParticipantsResponse422 } from './faker'
export { fakeExportOrganizerParticipantsStatus429 as fakeExportOrganizerParticipantsResponse429 } from './faker'
export { fakeExportOrganizerParticipantsStatus503 as fakeExportOrganizerParticipantsResponse503 } from './faker'
import { fakeExportAdminParticipantsPath, fakeExportAdminParticipantsQuery } from './faker'
export function fakeExportAdminParticipantsRequest(options: FactoryOptions = {}) {
    return {
        path: fakeExportAdminParticipantsPath(options),
        query: fakeExportAdminParticipantsQuery(options),
    }
}
export { fakeExportAdminParticipantsStatus200 as fakeExportAdminParticipantsResponse200 } from './faker'
export { fakeExportAdminParticipantsStatus401 as fakeExportAdminParticipantsResponse401 } from './faker'
export { fakeExportAdminParticipantsStatus403 as fakeExportAdminParticipantsResponse403 } from './faker'
export { fakeExportAdminParticipantsStatus404 as fakeExportAdminParticipantsResponse404 } from './faker'
export { fakeExportAdminParticipantsStatus409 as fakeExportAdminParticipantsResponse409 } from './faker'
export { fakeExportAdminParticipantsStatus422 as fakeExportAdminParticipantsResponse422 } from './faker'
export { fakeExportAdminParticipantsStatus429 as fakeExportAdminParticipantsResponse429 } from './faker'
export { fakeExportAdminParticipantsStatus503 as fakeExportAdminParticipantsResponse503 } from './faker'
import { fakeGetRegistrationHistoryPath, fakeGetRegistrationHistoryQuery } from './faker'
export function fakeGetRegistrationHistoryRequest(options: FactoryOptions = {}) {
    return {
        path: fakeGetRegistrationHistoryPath(options),
        query: fakeGetRegistrationHistoryQuery(options),
    }
}
export { fakeGetRegistrationHistoryStatus200 as fakeGetRegistrationHistoryResponse200 } from './faker'
export { fakeGetRegistrationHistoryStatus401 as fakeGetRegistrationHistoryResponse401 } from './faker'
export { fakeGetRegistrationHistoryStatus403 as fakeGetRegistrationHistoryResponse403 } from './faker'
export { fakeGetRegistrationHistoryStatus404 as fakeGetRegistrationHistoryResponse404 } from './faker'
export { fakeGetRegistrationHistoryStatus422 as fakeGetRegistrationHistoryResponse422 } from './faker'
import { fakeCreateGroupPaymentPath, fakeCreateGroupPaymentBody } from './faker'
export function fakeCreateGroupPaymentRequest(options: FactoryOptions = {}) {
    return { path: fakeCreateGroupPaymentPath(options), body: fakeCreateGroupPaymentBody(options) }
}
export { fakeCreateGroupPaymentStatus200 as fakeCreateGroupPaymentResponse200 } from './faker'
export { fakeCreateGroupPaymentStatus201 as fakeCreateGroupPaymentResponse201 } from './faker'
export { fakeCreateGroupPaymentStatus202 as fakeCreateGroupPaymentResponse202 } from './faker'
export { fakeCreateGroupPaymentStatus401 as fakeCreateGroupPaymentResponse401 } from './faker'
export { fakeCreateGroupPaymentStatus404 as fakeCreateGroupPaymentResponse404 } from './faker'
export { fakeCreateGroupPaymentStatus409 as fakeCreateGroupPaymentResponse409 } from './faker'
export { fakeCreateGroupPaymentStatus422 as fakeCreateGroupPaymentResponse422 } from './faker'
import { fakeGetGroupPaymentStatusPath } from './faker'
export function fakeGetGroupPaymentStatusRequest(options: FactoryOptions = {}) {
    return { path: fakeGetGroupPaymentStatusPath(options) }
}
export { fakeGetGroupPaymentStatusStatus200 as fakeGetGroupPaymentStatusResponse200 } from './faker'
export { fakeGetGroupPaymentStatusStatus401 as fakeGetGroupPaymentStatusResponse401 } from './faker'
export { fakeGetGroupPaymentStatusStatus404 as fakeGetGroupPaymentStatusResponse404 } from './faker'
import { fakeGetMyActiveEventRegistrationPath } from './faker'
export function fakeGetMyActiveEventRegistrationRequest(options: FactoryOptions = {}) {
    return { path: fakeGetMyActiveEventRegistrationPath(options) }
}
export { fakeGetMyActiveEventRegistrationStatus200 as fakeGetMyActiveEventRegistrationResponse200 } from './faker'
export { fakeGetMyActiveEventRegistrationStatus401 as fakeGetMyActiveEventRegistrationResponse401 } from './faker'
import { fakeCreateRegistrationGroupBody } from './faker'
export function fakeCreateRegistrationGroupRequest(options: FactoryOptions = {}) {
    return { body: fakeCreateRegistrationGroupBody(options) }
}
export { fakeCreateRegistrationGroupStatus200 as fakeCreateRegistrationGroupResponse200 } from './faker'
export { fakeCreateRegistrationGroupStatus201 as fakeCreateRegistrationGroupResponse201 } from './faker'
export { fakeCreateRegistrationGroupStatus401 as fakeCreateRegistrationGroupResponse401 } from './faker'
export { fakeCreateRegistrationGroupStatus404 as fakeCreateRegistrationGroupResponse404 } from './faker'
export { fakeCreateRegistrationGroupStatus409 as fakeCreateRegistrationGroupResponse409 } from './faker'
export { fakeCreateRegistrationGroupStatus422 as fakeCreateRegistrationGroupResponse422 } from './faker'
export { fakeCreateRegistrationGroupStatus429 as fakeCreateRegistrationGroupResponse429 } from './faker'
import { fakeCancelRegistrationPath } from './faker'
export function fakeCancelRegistrationRequest(options: FactoryOptions = {}) {
    return { path: fakeCancelRegistrationPath(options) }
}
export { fakeCancelRegistrationStatus200 as fakeCancelRegistrationResponse200 } from './faker'
export { fakeCancelRegistrationStatus401 as fakeCancelRegistrationResponse401 } from './faker'
export { fakeCancelRegistrationStatus404 as fakeCancelRegistrationResponse404 } from './faker'
export { fakeCancelRegistrationStatus409 as fakeCancelRegistrationResponse409 } from './faker'
export { fakeCancelRegistrationStatus422 as fakeCancelRegistrationResponse422 } from './faker'
import { fakeListCabinetEventsPath, fakeListCabinetEventsQuery } from './faker'
export function fakeListCabinetEventsRequest(options: FactoryOptions = {}) {
    return { path: fakeListCabinetEventsPath(options), query: fakeListCabinetEventsQuery(options) }
}
export { fakeListCabinetEventsStatus200 as fakeListCabinetEventsResponse200 } from './faker'
export { fakeListCabinetEventsStatus401 as fakeListCabinetEventsResponse401 } from './faker'
export { fakeListCabinetEventsStatus422 as fakeListCabinetEventsResponse422 } from './faker'
import { fakeListMyRegistrationsPath, fakeListMyRegistrationsQuery } from './faker'
export function fakeListMyRegistrationsRequest(options: FactoryOptions = {}) {
    return {
        path: fakeListMyRegistrationsPath(options),
        query: fakeListMyRegistrationsQuery(options),
    }
}
export { fakeListMyRegistrationsStatus200 as fakeListMyRegistrationsResponse200 } from './faker'
export { fakeListMyRegistrationsStatus401 as fakeListMyRegistrationsResponse401 } from './faker'
export { fakeListMyRegistrationsStatus422 as fakeListMyRegistrationsResponse422 } from './faker'
import { fakeGetMyRegistrationPath } from './faker'
export function fakeGetMyRegistrationRequest(options: FactoryOptions = {}) {
    return { path: fakeGetMyRegistrationPath(options) }
}
export { fakeGetMyRegistrationStatus200 as fakeGetMyRegistrationResponse200 } from './faker'
export { fakeGetMyRegistrationStatus401 as fakeGetMyRegistrationResponse401 } from './faker'
export { fakeGetMyRegistrationStatus404 as fakeGetMyRegistrationResponse404 } from './faker'
import { fakeGetMyEventRegistrationPath } from './faker'
export function fakeGetMyEventRegistrationRequest(options: FactoryOptions = {}) {
    return { path: fakeGetMyEventRegistrationPath(options) }
}
export { fakeGetMyEventRegistrationStatus200 as fakeGetMyEventRegistrationResponse200 } from './faker'
export { fakeGetMyEventRegistrationStatus401 as fakeGetMyEventRegistrationResponse401 } from './faker'
export { fakeGetMyEventRegistrationStatus404 as fakeGetMyEventRegistrationResponse404 } from './faker'
import { fakeGetMyRegistrationGroupPath } from './faker'
export function fakeGetMyRegistrationGroupRequest(options: FactoryOptions = {}) {
    return { path: fakeGetMyRegistrationGroupPath(options) }
}
export { fakeGetMyRegistrationGroupStatus200 as fakeGetMyRegistrationGroupResponse200 } from './faker'
export { fakeGetMyRegistrationGroupStatus401 as fakeGetMyRegistrationGroupResponse401 } from './faker'
export { fakeGetMyRegistrationGroupStatus404 as fakeGetMyRegistrationGroupResponse404 } from './faker'
