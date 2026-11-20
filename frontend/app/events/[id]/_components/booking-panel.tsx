import { Button } from '@repo/core/button'
import { cn } from '@repo/core/cn'

import type { Locale } from '#/i18n/messages'
import { getMessages } from '#/i18n/messages'

export type BookingAvailability = 'closed' | 'free' | 'open' | 'soldOut'

export interface BookingPanelProps {
    availability: BookingAvailability
    available: number
    capacity: number
    locale?: Locale
    priceLabel: string
    onRegister?: () => void
}

function seatsMeterTone(availability: BookingAvailability, available: number) {
    if (availability === 'soldOut' || availability === 'closed') {
        return 'bg-danger'
    }

    if (available <= 8) {
        return 'bg-warning'
    }

    return 'bg-success'
}

export function BookingPanel({
    availability,
    available,
    capacity,
    locale = 'ru',
    onRegister,
    priceLabel,
}: BookingPanelProps) {
    const t = getMessages(locale).booking
    const closed = availability === 'soldOut' || availability === 'closed'
    const meterWidth = closed || capacity <= 0
        ? 0
        : Math.min(100, Math.max(0, (available / capacity) * 100))
    const seatsText = closed ? t.seatsOut : `${available} ${t.seatsLeft}`

    return (
        <aside
            aria-label={t.participation}
            className={`
                sticky top-[100px] w-[360px] max-w-full overflow-hidden
                rounded-(--eventhub-radius-lg) border border-input bg-card text-sm shadow-sm
            `}
        >
            <div className="p-[26px]">
                <p className="mb-1 font-display text-[34px] leading-[1.2]">{priceLabel}</p>
                <p className="text-xs text-muted-foreground">
                    {availability === 'free' ? t.freeEntry : t.perPerson}
                </p>
                <div
                    aria-hidden="true"
                    className={`
                        mt-[22px] mb-2.5 h-[7px] overflow-hidden rounded-full bg-(--neutral-soft)
                    `}
                >
                    <span
                        className={cn('block h-full rounded-full', seatsMeterTone(availability, available))}
                        style={{ width: `${meterWidth}%` }}
                    />
                </div>
                <p className="mb-5 flex justify-between gap-3 text-sm">
                    <strong>{seatsText}</strong>
                    <span className="text-muted-foreground">
                        {t.of} {capacity}
                    </span>
                </p>
                <p className="text-xs text-muted-foreground">{t.updated}</p>
            </div>
            <div
                className={`
                    relative border-t-2 border-dashed border-input px-[26px] pt-[22px] pb-[26px]
                `}
            >
                <span
                    aria-hidden="true"
                    className={`
                        absolute -top-3 -left-3 size-[22px] rounded-full border border-input
                        bg-background
                    `}
                />
                <span
                    aria-hidden="true"
                    className={`
                        absolute -top-3 -right-3 size-[22px] rounded-full border border-input
                        bg-background
                    `}
                />
                {closed
                    ? (
                            <div>
                                <p
                                    className={`
                                        rounded-(--eventhub-radius-sm) bg-(--neutral-soft) p-4
                                        text-center text-sm font-bold text-muted-foreground
                                    `}
                                >
                                    {t.registrationClosed}
                                </p>
                                <p className="mt-3 text-xs text-muted-foreground">
                                    {availability === 'closed' ? t.registrationClosedText : t.soldOutText}
                                </p>
                            </div>
                        )
                    : (
                            <>
                                <Button className="w-full" size="lg" onClick={onRegister}>
                                    {t.register}
                                </Button>
                                <Button className="mt-2 w-full" size="sm" variant="ghost">
                                    {t.registerColleagues}
                                </Button>
                            </>
                        )}
                <p className="mt-3 mb-0 text-xs text-muted-foreground">{t.honestSeats}</p>
            </div>
        </aside>
    )
}

export interface MobileBookingBarProps {
    availability: BookingAvailability
    available: number
    capacity: number
    locale?: Locale
    priceLabel: string
    onRegister?: () => void
}

export function MobileBookingBar({
    availability,
    available,
    capacity,
    locale = 'ru',
    onRegister,
    priceLabel,
}: MobileBookingBarProps) {
    const t = getMessages(locale).booking
    const closed = availability === 'soldOut' || availability === 'closed'

    if (closed) {
        return null
    }

    return (
        <div
            className={`
                fixed inset-x-0 bottom-0 z-50 flex items-center justify-between gap-3 border-t
                border-input bg-card/95 px-[18px] pt-3 pb-[calc(12px+env(safe-area-inset-bottom))]
                backdrop-blur-lg
            `}
        >
            <div className="min-w-0">
                <strong className="block text-base whitespace-nowrap">{priceLabel}</strong>
                <span className="block text-[10px] text-muted-foreground">
                    {available} {t.seatsLeft} {t.of} {capacity}
                </span>
            </div>
            <Button className="shrink-0" onClick={onRegister}>
                {t.register}
            </Button>
        </div>
    )
}
