import { cn } from '@repo/core/cn'

export const eventHeroClassName = cn(`
    relative overflow-hidden rounded-lg bg-(--event-artwork-color,var(--eventhub-hero-surface))
    px-5.5 py-7 text-[#20211d]
    md:p-9
    [@media(width>900px)]:p-12
`)

export const eventHeroGridClassName = cn(`
    relative z-1 grid grid-cols-1 items-stretch gap-12
    md:grid-cols-[minmax(0,1fr)_160px]
`)

export const eventFactsGridClassName = cn(`
    mt-7 grid grid-cols-1 gap-6
    md:mt-10 md:grid-cols-[minmax(0,1fr)_310px] md:gap-7
    [@media(width>900px)]:grid-cols-[minmax(0,1fr)_360px] [@media(width>900px)]:gap-12
`)
