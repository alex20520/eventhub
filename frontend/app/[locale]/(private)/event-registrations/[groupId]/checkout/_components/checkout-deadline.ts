export function checkoutRemainingSeconds(holdExpiresAt: string | null, now: number): number | null {
    if (holdExpiresAt === null) {
        return null
    }

    return Math.max(0, Math.ceil((Date.parse(holdExpiresAt) - now) / 1000))
}

export function checkoutCountdown(seconds: number): string {
    const minutes = Math.floor(seconds / 60)
    return `${String(minutes).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`
}
