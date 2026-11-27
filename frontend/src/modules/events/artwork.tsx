import { eventArtworkVariant } from '#/modules/events/artwork-variant'

export function EventArtwork({ sourceId }: { sourceId: string }) {
    const { color, pattern } = eventArtworkVariant(sourceId)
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
                {pattern === 0 && (
                    <>
                        <circle cx="650" cy="70" r="150" />
                        <path d="M40 360l120-120 120 120-120 120z" />
                    </>
                )}
                {pattern === 1 && (
                    <>
                        <path d="M360 120L850-40M360 230L850 70M360 340L850 180" />
                        <circle cx="100" cy="370" r="110" />
                    </>
                )}
                {pattern === 2 && (
                    <>
                        <circle cx="640" cy="160" r="110" fill="#20211d" stroke="none" />
                        <circle cx="150" cy="300" r="80" strokeWidth="40" />
                    </>
                )}
            </g>
        </svg>
    )
}
