import { eventArtworkVariant } from '#/modules/events/artwork-variant'

export function EventArtwork({ sourceId, banner = false }: { sourceId: string; banner?: boolean }) {
    const { color, pattern } = eventArtworkVariant(sourceId)
    if (banner) {
        return (
            <div aria-hidden="true" data-event-artwork="" className={`
                pointer-events-none absolute -top-[130px] -right-[140px] box-content
                size-[180px] rounded-full border-[34px] border-[#20211d]
                md:top-1/2 md:right-auto md:left-1/2 md:size-[clamp(220px,24vw,300px)]
                md:-translate-1/2 md:border-[clamp(36px,4vw,56px)]
            `} />
        )
    }

    const upper = [
        <circle key="ring" cx="650" cy="70" r="150" />,
        <path key="lines" d="M360 120L850-40M360 230L850 70M360 340L850 180" />,
        <circle key="dot" cx="640" cy="160" r="110" fill="#20211d" stroke="none" />,
    ][pattern]
    const lower = [
        <path key="diamond" d="M40 360l120-120 120 120-120 120z" />,
        <circle key="circle" cx="100" cy="370" r="110" />,
        <circle key="ring" cx="150" cy="300" r="80" strokeWidth="40" />,
    ][pattern]


    return (
        <svg
            aria-hidden="true"
            className="pointer-events-none absolute inset-0 size-full"
            data-event-artwork=""
            focusable="false"
            preserveAspectRatio="xMidYMid slice"
            viewBox="0 0 800 400"
        >
            <rect width="800" height="400" fill={color} />
            <g fill="none" stroke="#20211d" strokeWidth="64">
                {upper}
                {lower}
            </g>
        </svg>
    )
}
