import type { Metadata } from 'next'
import type { ReactNode } from 'react'

import { Toaster } from '@repo/core/toast'
import Script from 'next/script'
import { NuqsAdapter } from 'nuqs/adapters/next/app'

import { DocumentSettings } from '#/components/eventhub/document-settings'
import { SiteFooter } from '#/components/eventhub/site-footer'
import { SiteHeader } from '#/components/eventhub/site-header'
import { themeInitScript } from '#/components/eventhub/theme'
import { FormDevtoolsProvider } from '#/components/providers/form-devtools-provider'
import { QueryProvider } from '#/components/providers/query-provider'
import { getLocale } from '#/i18n/locale'
import { getMessages, locales } from '#/i18n/messages'

import '#/styles/globals.css'

export async function generateMetadata(): Promise<Metadata> {
    const labels = getMessages(await getLocale())

    return {
        description: labels.metadata.siteDescription,
        title: 'EventHub',
    }
}

export type RootLayoutProps = Readonly<{ children: ReactNode }>

export function generateStaticParams() {
    return locales.map((locale) => ({ locale }))
}

export default async function RootLayout({ children }: RootLayoutProps) {
    const locale = await getLocale()

    return (
        <html lang={locale} suppressHydrationWarning>
            <body className="antialiased">
                <DocumentSettings locale={locale} />
                <Script id="eventhub-theme" strategy="beforeInteractive">
                    {themeInitScript}
                </Script>
                <NuqsAdapter>
                    <QueryProvider>
                        <div className={`
                            relative flex min-h-dvh w-full flex-col overflow-clip bg-background
                            antialiased
                        `}>
                            <a className={`
                                sr-only
                                focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-50
                                focus:rounded-sm focus:bg-secondary focus:px-4 focus:py-2
                                focus:text-secondary-foreground
                            `} href="#main-content">
                                {getMessages(locale).event.skip}
                            </a>
                            <SiteHeader locale={locale} />
                            <main className="min-w-0 flex-1" id="main-content" tabIndex={-1}>
                                {children}
                            </main>
                            <SiteFooter locale={locale} />
                            <Toaster />
                        </div>
                    </QueryProvider>
                </NuqsAdapter>
                <FormDevtoolsProvider />
            </body>
        </html>
    )
}
