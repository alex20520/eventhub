import type { ErrorBoundaryProps } from '@sentry/nextjs'

import { Button } from '@repo/core/button'
import { cn } from '@repo/core/cn'
import { typographyPresetVariants } from '@repo/core/typography/preset-variants'
import { TypographyPreset } from '@repo/core/typography/typography-preset'
import { ErrorBoundary as SentryBoundary } from '@sentry/nextjs'

interface ErrorFallbackProps {
    description?: string
    error: unknown
    title?: string
    resetError: () => void
}

const DEFAULT_ERROR_TITLE = 'Техническая ошибка'

const DEFAULT_ERROR_TEXT = `Извините, возникла неожиданная техническая неполадка. 
Мы прилагаем все усилия для решения этой проблемы как можно скорее. 
Пожалуйста, попробуйте обновить страницу или вернуться позже.`

export function ErrorFallback({ description, error, resetError, title }: ErrorFallbackProps) {
    return (
        <div className={cn(typographyPresetVariants({ preset: 'body' }), `
            flex max-w-(--breakpoint-sm) flex-col gap-4 rounded-2xl border border-solid p-4
        `)} data-testid="error-boundary">
            <TypographyPreset as="h3" preset="section-title">
                {title ?? DEFAULT_ERROR_TITLE}
            </TypographyPreset>

            <TypographyPreset as="p" preset="body">
                {description ?? DEFAULT_ERROR_TEXT}
            </TypographyPreset>

            <pre
                className={cn(
                    typographyPresetVariants({ preset: 'technical-value' }),
                    'whitespace-pre-wrap',
                )}
            >
                {error instanceof Error ? error.message : String(error)}
            </pre>

            <Button type="button" variant="outline" onClick={resetError}>
                Попробовать еще
            </Button>
        </div>
    )
}

export function ErrorBoundary({ children, fallback, onError, onReset }: ErrorBoundaryProps) {
    return (
        <SentryBoundary fallback={fallback ?? ErrorFallback} onError={onError} onReset={onReset}>
            {children}
        </SentryBoundary>
    )
}
