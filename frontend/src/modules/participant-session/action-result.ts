export type ParticipantActionResult<T> =
    | { data: T; kind: 'accepted'; status: number }
    | {
          error: { code: string; details?: Record<string, unknown>; requestId?: string }
          kind: 'limited' | 'rejected' | 'unknown'
          retryAfter: string | null
          status: number
      }

export type EmailCodeRequestResult =
    | { retryAfter: string | null; status: 'rate-limited' }
    | { status: 'accepted' | 'forbidden' | 'invalid-email' | 'unavailable' }
