import type { ReactNode } from 'react'

export default function EventLayout({ children }: { children: ReactNode }) {
    return (
        <div className={`
            eventhub-container scroll-mt-20 pt-6 pb-16
            md:pt-8
        `} id="event-content" tabIndex={-1}>
            {children}
        </div>
    )
}
