import type { Metadata } from 'next'
import type { ReactNode } from 'react'

import { Toaster } from '@repo/core/toast'
import Script from 'next/script'
import { NuqsAdapter } from 'nuqs/adapters/next/app'
import { Suspense } from 'react'

import { themeInitScript } from '#/components/eventhub/theme'
import { FormDevtoolsProvider } from '#/components/providers/form-devtools-provider'
import { QueryProvider } from '#/components/providers/query-provider'
import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'

import '#/styles/globals.css'

export async function generateMetadata(): Promise<Metadata> {
    const labels = getMessages(await getLocale())

    return {
        description: labels.metadata.siteDescription,
        title: 'EventHub',
    }
}

export type RootLayoutProps = Readonly<{ children: ReactNode }>

export default function RootLayout({ children }: RootLayoutProps) {
    return (
        <Suspense>
            <LocalizedRoot>{children}</LocalizedRoot>
        </Suspense>
    )
}

async function LocalizedRoot({ children }: RootLayoutProps) {
    const locale = await getLocale()

    return (
        <html lang={locale} suppressHydrationWarning>
            <body className="antialiased">
                <Script id="eventhub-theme" strategy="beforeInteractive">
                    {themeInitScript}
                </Script>
                <NuqsAdapter>
                    <QueryProvider>
                        <div className={`
                            relative flex size-full flex-col overflow-clip bg-background antialiased
                        `}>
                            {children}
                            <Toaster />
                        </div>
                    </QueryProvider>
                </NuqsAdapter>
                <FormDevtoolsProvider />
            </body>
        </html>
    )
}
