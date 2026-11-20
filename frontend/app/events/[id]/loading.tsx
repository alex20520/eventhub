import { Skeleton } from '@repo/core/skeleton'

import { getMessages } from '#/i18n/messages'
import {
    eventFactsGridClassName,
    eventHeroClassName,
    eventHeroGridClassName,
} from '@/events/[id]/_components/event-layout'

export default function EventLoading() {
    return (
        <div aria-busy="true" role="status">
            <span className="sr-only">
                <span className="[:lang(en)]:hidden">{getMessages('ru').event.loading}</span>
                <span className={`
                    hidden
                    [:lang(en)]:inline
                `}>{getMessages('en').event.loading}</span>
            </span>
            <div className={eventHeroClassName}>
                <div className={eventHeroGridClassName}>
                    <Skeleton aria-hidden="true" className={`
                        h-lh w-4/5 rounded-md bg-white/20 text-hero-mobile leading-[1.13]
                        md:text-hero
                    `} />
                    <Skeleton aria-hidden="true" className={`
                            hidden h-[158px] w-full rounded-md bg-white/20
                            md:block
                        `} />
                </div>
            </div>
            <div className={eventFactsGridClassName}>
                <div className="grid content-start gap-4">
                    <Skeleton aria-hidden="true" className={`
                            h-7 w-56 rounded-md
                            motion-reduce:animate-none
                        `} />
                    <Skeleton aria-hidden="true" className={`
                            h-4 w-full rounded-md
                            motion-reduce:animate-none
                        `} />
                    <Skeleton aria-hidden="true" className={`
                            h-4 w-11/12 rounded-md
                            motion-reduce:animate-none
                        `} />
                    <Skeleton aria-hidden="true" className={`
                            h-4 w-3/5 rounded-md
                            motion-reduce:animate-none
                        `} />
                </div>
                <Skeleton aria-hidden="true" className={`
                    h-64 w-full rounded-(--eventhub-radius-lg)
                    motion-reduce:animate-none
                `} />
            </div>
        </div>
    )
}
