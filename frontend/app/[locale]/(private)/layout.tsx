import type { ReactNode } from 'react'

export default function PrivateLayout({ children }: { children: ReactNode }) {
    return <div className={`
        eventhub-container py-10
        sm:py-16
    `}>{children}</div>
}
