import type { MyRegistrationGroupResponse, MyRegistrationResponse } from '@repo/api'

import {
    zGetMyEventRegistrationResponse,
    zMyRegistrationGroupResponse,
    zMyRegistrationResponse,
} from '@repo/api/schemas'

type DetailData = MyRegistrationGroupResponse | MyRegistrationResponse

const detailSchemas = {
    event: zGetMyEventRegistrationResponse,
    group: zMyRegistrationGroupResponse,
    place: zMyRegistrationResponse,
}

export function parseDetail(
    body: unknown,
    kind: 'event' | 'group' | 'place',
    resourceId: string,
): DetailData {
    const data = detailSchemas[kind].parse(body)
    const id = detailId(data, kind)

    if (id !== resourceId || ('group' in data && !data.group.isGroupAuthor)) {
        throw new Error('cabinet_detail_read_failed')
    }

    return data
}

function detailId(data: DetailData, kind: 'event' | 'group' | 'place') {
    if ('group' in data) {
        return data.group.groupId
    }

    return kind === 'event' ? data.registration.groupId : data.registration.registrationId
}
