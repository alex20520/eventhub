import type { ReactNode } from 'react'

import type { Locale } from '#/i18n/messages'

import {
    Breadcrumb,
    BreadcrumbItem,
    BreadcrumbLink,
    BreadcrumbList,
    BreadcrumbPage,
    BreadcrumbSeparator,
} from '@repo/core/breadcrumb'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { getHistoryMessages } from '#/modules/management/history-messages'

export function EventsWorkspace({
    children,
    currentPage,
    locale,
    participantsHref,
    scope,
}: {
    children: ReactNode
    currentPage: 'events' | 'participants' | 'registration'
    locale: Locale
    participantsHref?: string
    scope: 'admin' | 'organizer'
}) {
    const messages = getMessages(locale)
    const labels = messages.management
    const isRegistration = currentPage === 'registration'

    return (
        <div className={`
            -mt-4 grid min-w-0 content-start gap-6
            sm:-mt-6
        `}>
            <Breadcrumb aria-label={messages.event.breadcrumb}>
                <BreadcrumbList className="items-start gap-2 text-xs">
                    <BreadcrumbItem>
                        {currentPage === 'events' ? (
                            <BreadcrumbPage>{labels.events}</BreadcrumbPage>
                        ) : (
                            <BreadcrumbLink
                                className="hover:underline"
                                render={
                                    <Link
                                        prefetch={false}
                                        href={localizedPath(`/${scope}`, locale)}
                                    />
                                }
                            >
                                {labels.events}
                            </BreadcrumbLink>
                        )}
                    </BreadcrumbItem>
                    {currentPage !== 'events' && (
                        <>
                            <BreadcrumbSeparator />
                            <BreadcrumbItem>
                                {isRegistration ? (
                                    participantsHref !== undefined ? (
                                        <BreadcrumbLink
                                            className="hover:underline"
                                            render={
                                                <Link prefetch={false} href={participantsHref} />
                                            }
                                        >
                                            {labels.participants}
                                        </BreadcrumbLink>
                                    ) : (
                                        <span>{labels.participants}</span>
                                    )
                                ) : (
                                    <BreadcrumbPage>{labels.participants}</BreadcrumbPage>
                                )}
                            </BreadcrumbItem>
                        </>
                    )}
                    {isRegistration && (
                        <>
                            <BreadcrumbSeparator />
                            <BreadcrumbItem className="min-w-0">
                                <BreadcrumbPage className="wrap-anywhere">
                                    {getHistoryMessages(locale).title}
                                </BreadcrumbPage>
                            </BreadcrumbItem>
                        </>
                    )}
                </BreadcrumbList>
            </Breadcrumb>
            {children}
        </div>
    )
}
