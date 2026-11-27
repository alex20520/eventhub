import { connection } from 'next/server'
import { Suspense } from 'react'

import { Hero } from '@/(public)/(home)/_components/hero'

export const instant = false

export default function HomePage() {
    return (
        <main className="w-full">
            <Hero />
            <Suspense>
                <LocaleRequest />
            </Suspense>
        </main>
    )
}

async function LocaleRequest() {
    // The legacy home page's document language and metadata use request preferences.
    await connection()
    return null
}
