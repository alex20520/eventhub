'use client'

import type { Messages } from '#/i18n/messages'
import type { AuthCodeStep } from '#/modules/participant-session/auth/auth-email'

import { useRouter } from 'next/navigation'
import { useState } from 'react'

import { AuthCode } from '#/modules/participant-session/auth/auth-code'
import { AuthEmail } from '#/modules/participant-session/auth/auth-email'
import { notifyCookieChange } from '#/modules/participant-session/session-sync'

export function AuthFlow({
    labels,
    onAuthenticated,
    reloadAfterVerification = false,
    returnPath,
}: {
    labels: Messages['auth']
    reloadAfterVerification?: boolean
    returnPath: string
    onAuthenticated?: () => Promise<boolean>
}) {
    const router = useRouter()
    const [codeStep, setCodeStep] = useState<AuthCodeStep | null>(null)
    const [email, setEmail] = useState('')
    const [authenticated, setAuthenticated] = useState(false)

    if (authenticated) {
        return (
            <section aria-labelledby="auth-verified-title" className="grid gap-4">
                <h1
                    ref={(element) => element?.focus()}
                    id="auth-verified-title"
                    className="font-display text-3xl"
                    tabIndex={-1}
                >
                    {labels.signedInTitle}
                </h1>
                <p role="status">{labels.signedIn}</p>
            </section>
        )
    }

    if (codeStep !== null) {
        return (
            <AuthCode
                labels={labels}
                step={codeStep}
                onChangeEmail={() => {
                    setEmail(codeStep.email)
                    setCodeStep(null)
                }}
                onVerified={async () => {
                    notifyCookieChange('login')

                    if (onAuthenticated && !(await onAuthenticated())) {
                        return
                    }

                    setCodeStep(null)
                    setEmail('')
                    setAuthenticated(true)

                    // The server page passes only an allowed continuation path.
                    // Signing in never submits a registration or payment.
                    if (reloadAfterVerification) {
                        // Router Cache мог сохранить редирект защищённой страницы до входа.
                        globalThis.location.replace(returnPath)
                    } else {
                        router.replace(returnPath)
                    }
                }}
            />
        )
    }

    return (
        <AuthEmail
            focusEmail={email !== ''}
            initialEmail={email}
            labels={labels}
            onContinue={setCodeStep}
        />
    )
}
