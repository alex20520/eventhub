import type { RegistrationHistoryPage } from '@repo/api'
import type { QueryClient, QueryKey } from '@tanstack/react-query'

import {
    hasPendingFinancialResult,
    isPaymentResultPending,
} from '#/modules/registration/financial-result'

export function hasPendingAdminResult(data: RegistrationHistoryPage | string | undefined) {
    if (typeof data !== 'object') {
        return false
    }

    return (
        hasPendingFinancialResult([data.registration]) ||
        data.registration.payment?.some(isPaymentResultPending) === true
    )
}

export function observeAdminResult(
    client: QueryClient,
    queryKey: QueryKey,
    visibility: Pick<Document, 'addEventListener' | 'removeEventListener' | 'visibilityState'>,
    focus: Pick<Window, 'addEventListener' | 'removeEventListener'>,
) {
    const query = client.getQueryCache().find({ queryKey, exact: true })
    let timer: ReturnType<typeof setTimeout> | undefined
    let deadline: number | null = null
    let stopped = false
    let disposed = false
    let focused = visibility.visibilityState === 'visible'

    function clearTimer() {
        clearTimeout(timer)
        timer = undefined
    }

    function update() {
        clearTimer()

        if (disposed || visibility.visibilityState !== 'visible') {
            return
        }

        const state = client.getQueryState<RegistrationHistoryPage | string>(queryKey)

        if (
            !state ||
            (state.fetchStatus === 'idle' &&
                (state.status === 'error' || typeof state.data === 'string'))
        ) {
            stopped = true
            return
        }

        if (state.fetchStatus !== 'idle') {
            return
        }

        if (!hasPendingAdminResult(state.data)) {
            deadline = null
            return
        }

        if (stopped) {
            return
        }

        deadline ??= Date.now() + 60_000

        if (Date.now() >= deadline) {
            stopped = true
            return
        }

        timer = setTimeout(
            () => {
                if (deadline !== null && Date.now() < deadline) {
                    read()
                } else {
                    stopped = true
                }
            },
            Math.min(3000, deadline - Date.now()),
        )
    }

    function read() {
        // Используем тот же защищённый GET и дедупликацию React Query, без команд.
        void client.refetchQueries({ queryKey, exact: true }, { cancelRefetch: false })
    }

    function resume() {
        if (disposed || visibility.visibilityState !== 'visible') {
            return
        }

        clearTimer()
        deadline = Date.now() + 60_000
        stopped = false
        read()
    }

    function onVisibilityChange() {
        clearTimer()
        focused = visibility.visibilityState === 'visible'

        if (focused) {
            resume()
        } else {
            deadline = null
            void client.cancelQueries({ queryKey, exact: true })
        }
    }

    function onFocus() {
        if (focused) {
            return
        }

        focused = true
        resume()
    }

    function onBlur() {
        focused = false
    }

    const unsubscribe = client.getQueryCache().subscribe((event) => {
        if (event.query === query && event.type === 'updated') {
            update()
        }
    })
    visibility.addEventListener('visibilitychange', onVisibilityChange)
    focus.addEventListener('focus', onFocus)
    focus.addEventListener('blur', onBlur)
    update()

    return () => {
        disposed = true
        clearTimer()
        unsubscribe()
        visibility.removeEventListener('visibilitychange', onVisibilityChange)
        focus.removeEventListener('focus', onFocus)
        focus.removeEventListener('blur', onBlur)
        void client.cancelQueries({ queryKey, exact: true })
    }
}
