export function retryDeadline(header: string | null, fallback: number | undefined, now: number) {
    const headerDeadline =
        header !== null && /^\d+$/.test(header)
            ? now + Number(header) * 1000
            : Date.parse(header ?? '')
    const deadline = Number.isSafeInteger(headerDeadline)
        ? headerDeadline
        : now + (fallback ?? 0) * 1000
    return Number.isSafeInteger(deadline) && deadline > now ? deadline : null
}
