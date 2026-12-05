function sessionOwner(identity: unknown) {
    if (
        typeof identity === 'object' &&
        identity !== null &&
        'user' in identity &&
        typeof identity.user === 'object' &&
        identity.user !== null &&
        'id' in identity.user &&
        typeof identity.user.id === 'string' &&
        identity.user.id !== '' &&
        'email' in identity.user &&
        typeof identity.user.email === 'string' &&
        identity.user.email !== ''
    ) {
        const roles =
            'roles' in identity.user && Array.isArray(identity.user.roles)
                ? identity.user.roles.filter((role): role is string => typeof role === 'string')
                : []

        return { id: identity.user.id, email: identity.user.email, roles }
    }
    return null
}

export async function readSessionIdentity() {
    const response = await fetch('/api/participant/session', {
        credentials: 'same-origin',
        cache: 'no-store',
    })

    if (response.status === 401) {
        return { status: 'expired' as const }
    }

    const owner = response.status === 200 ? sessionOwner(await response.json()) : null
    return { status: 'read' as const, owner }
}
