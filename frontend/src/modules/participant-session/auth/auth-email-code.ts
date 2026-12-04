import type { EmailCodeRequestResult } from '#/modules/participant-session/action-result'

import { requestEmailCodeAction } from '@/participant-actions'

export async function requestParticipantEmailCode(email: string): Promise<EmailCodeRequestResult> {
    try {
        return await requestEmailCodeAction(email)
    } catch {
        return { status: 'unavailable' }
    }
}
