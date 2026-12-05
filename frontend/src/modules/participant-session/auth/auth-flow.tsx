'use client'

import type { Messages } from '#/i18n/messages'
import type { AuthCodeStep } from '#/modules/participant-session/auth/auth-email'

import { TypographyPreset } from '@repo/core/typography'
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
            <TypographyPreset
                as="section"
                preset="body"
                aria-labelledby="auth-verified-title"
                className="grid gap-4 wrap-anywhere"
            >
                <TypographyPreset
                    ref={(element) => element?.focus()}
                    as="h1"
                    preset="page-title"
                    id="auth-verified-title"
                    tabIndex={-1}
                >
                    {labels.signedInTitle}
                </TypographyPreset>
                <p role="status">{labels.signedIn}</p>
            </TypographyPreset>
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
