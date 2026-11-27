import { cn } from '@repo/core/cn'

export const eventHeroClassName = cn(`
    relative overflow-hidden rounded-lg bg-(--eventhub-hero-surface) px-5.5 py-7
    text-(--eventhub-hero-ink)
    before:pointer-events-none before:absolute before:top-[-130px] before:right-[-140px]
    before:size-45 before:rounded-full before:border-34 before:border-(--poster-orange)
    before:content-['']
    after:pointer-events-none after:absolute after:right-[8%] after:bottom-[-66px] after:size-21
    after:rotate-28 after:bg-(--poster-lime) after:content-['']
    md:rounded-xl md:p-9
    md:before:top-[-230px] md:before:right-[-170px] md:before:size-105 md:before:border-[4.5rem]
    md:after:right-[16%] md:after:-bottom-27.5 md:after:size-37.5
    [@media(width<=380px)]:before:hidden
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
