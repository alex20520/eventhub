import type { Locale } from '#/i18n/messages'

import { Button, buttonVariants } from '@repo/core/button'
import { cn } from '@repo/core/cn'
import { TypographyPreset, typographyPresetVariants } from '@repo/core/typography'
import Link from 'next/link'

import { PlaceStatus } from '#/components/eventhub/place-status'
import { getMessages } from '#/i18n/messages'
import { seatStates } from '#/modules/registration/registration-status'

export type BookingAvailability = 'closed' | 'free' | 'open' | 'scheduled' | 'soldOut'

export type OwnBooking =
    | { href: string; status: 'confirmed' | 'pending_payment' }
    | { status: 'error'; retry: () => void }
    | { status: 'loading' | 'none' }

const noOwnBooking: OwnBooking = { status: 'none' }

function OwnBookingAction({ booking, locale }: { booking: OwnBooking; locale: Locale }) {
    const t = getMessages(locale).booking

    if (booking.status === 'confirmed' || booking.status === 'pending_payment') {
        return (
            <div className="grid justify-items-start gap-3">
                <PlaceStatus state={seatStates[booking.status]} locale={locale} />
                <Link
                    href={booking.href}
                    prefetch={false}
                    className={cn(buttonVariants({ size: 'lg' }), 'w-full')}
                >
                    {getMessages(locale).registration.openApplication}
                </Link>
            </div>
        )
    }

    if (booking.status === 'error') {
        return (
            <div className="grid gap-2">
                <TypographyPreset as="p" preset="body" role="alert">
                    {t.readFailed}
                </TypographyPreset>
                <Button variant="outline" onClick={() => booking.retry()}>
                    {t.retry}
                </Button>
            </div>
        )
    }
    return (
        <Button className="w-full" disabled>
            {t.checking}
        </Button>
    )
}

export interface BookingPanelProps {
    availability: BookingAvailability
    availabilityFresh?: boolean
    available: number
    capacity: number
    closedDescription?: string
    locale?: Locale
    opensAtLabel?: string
    ownBooking?: OwnBooking
    priceLabel: string
    registrationHref: string
}

function seatsMeterTone(availability: BookingAvailability, available: number) {
    if (availability === 'soldOut' || availability === 'closed') {
        return 'bg-(--danger)'
    }

    if (available <= 8) {
        return 'bg-(--warning)'
    }

    return 'bg-(--success)'
}

function BookingActions({
    availability,
    availabilityFresh = true,
    closedDescription,
    locale = 'ru',
    opensAtLabel,
    ownBooking = noOwnBooking,
    registrationHref,
}: Pick<
    BookingPanelProps,
    | 'availability'
    | 'availabilityFresh'
    | 'closedDescription'
    | 'locale'
    | 'opensAtLabel'
    | 'ownBooking'
    | 'registrationHref'
>) {
    const t = getMessages(locale).booking
    const hasOwnSeat = ownBooking.status === 'confirmed' || ownBooking.status === 'pending_payment'
    const canRegister = availabilityFresh && (availability === 'open' || availability === 'free')
    const ownUnavailable = ownBooking.status === 'loading' || ownBooking.status === 'error'

    if (hasOwnSeat || ownUnavailable) {
        return (
            <>
                <OwnBookingAction booking={ownBooking} locale={locale} />
                {canRegister ? <ColleaguesLink href={registrationHref} locale={locale} /> : null}
            </>
        )
    }

    if (availability === 'scheduled') {
        return (
            <div className="space-y-3">
                <TypographyPreset
                    as="p"
                    preset="body"
                    className="rounded-sm bg-info-soft p-4 text-info"
                >
                    <TypographyPreset as="strong" preset="label">
                        {t.opensAt}
                    </TypographyPreset>
                    {opensAtLabel !== undefined && opensAtLabel !== '' ? (
                        <span className="mt-1 block">{opensAtLabel}</span>
                    ) : null}
                </TypographyPreset>
                <Button className="w-full" size="lg" disabled>
                    {t.notOpen}
                </Button>
            </div>
        )
    }

    if (availability === 'closed' || availability === 'soldOut') {
        return (
            <div>
                <TypographyPreset as="p" preset="label" className={`
                    rounded-sm bg-(--neutral-soft) p-4 text-center
                    text-muted-foreground
                `}>
                    {t.registrationClosed}
                </TypographyPreset>
                <TypographyPreset as="p" preset="body" className="mt-3 text-muted-foreground">
                    {closedDescription ??
                        (availability === 'closed' ? t.registrationClosedText : t.soldOutText)}
                </TypographyPreset>
            </div>
        )
    }
    return (
        <>
            <Link
                href={registrationHref}
                prefetch={false}
                className={cn(buttonVariants({ size: 'lg' }), 'w-full')}
            >
                {t.register}
            </Link>
            <ColleaguesLink href={registrationHref} locale={locale} />
        </>
    )
}

function ColleaguesLink({ href, locale }: { href: string; locale: Locale }) {
    return (
        <Link
            href={`${href}?mode=group`}
            prefetch={false}
            className={cn(buttonVariants({ size: 'sm', variant: 'ghost' }), 'mt-2 w-full')}
        >
            {getMessages(locale).booking.registerColleagues}
        </Link>
    )
}

export function BookingPanel({
    availability,
    availabilityFresh,
    available,
    capacity,
    closedDescription,
    locale = 'ru',
    opensAtLabel,
    ownBooking,
    priceLabel,
    registrationHref,
}: BookingPanelProps) {
    const t = getMessages(locale).booking
    const meterWidth = capacity <= 0 ? 0 : Math.min(100, Math.max(0, (available / capacity) * 100))
    const seatsText = available === 0 ? t.seatsOut : `${available} ${t.seatsLeft}`

    return (
        <aside
            aria-label={t.participation}
            className={cn(typographyPresetVariants({ preset: 'body' }), `
                sticky top-[100px] w-[360px] max-w-full overflow-hidden rounded-lg border
                border-input bg-card wrap-anywhere shadow-sm
            `)}
        >
            <div className="p-6">
                <TypographyPreset as="p" preset="section-title" className="mb-1">
                    {priceLabel}
                </TypographyPreset>
                <TypographyPreset as="p" preset="body" className="text-muted-foreground">
                    {availability === 'free' ? t.freeEntry : t.perPerson}
                </TypographyPreset>
                <div aria-hidden="true" className={`
                    mt-6 mb-2 h-2 overflow-hidden rounded-full bg-(--neutral-soft)
                `}>
                    <span
                        className={cn(
                            'block h-full rounded-full',
                            seatsMeterTone(availability, available),
                        )}
                        style={{ width: `${meterWidth}%` }}
                    />
                </div>
                <TypographyPreset as="p" preset="body" className="mb-5 flex justify-between gap-3">
                    <TypographyPreset as="strong" preset="label">
                        {seatsText}
                    </TypographyPreset>
                    <span className="text-muted-foreground">
                        {t.of} {capacity}
                    </span>
                </TypographyPreset>
                <TypographyPreset as="p" preset="body" className="text-muted-foreground">
                    {t.updated}
                </TypographyPreset>
            </div>
            <div className="relative border-t-2 border-dashed border-input p-6">
                <span aria-hidden="true" className={`
                    absolute -top-3 -left-3 size-[22px] rounded-full border border-input
                    bg-background
                `} />
                <span aria-hidden="true" className={`
                    absolute -top-3 -right-3 size-[22px] rounded-full border border-input
                    bg-background
                `} />
                <BookingActions
                    availability={availability}
                    availabilityFresh={availabilityFresh}
                    closedDescription={closedDescription}
                    locale={locale}
                    opensAtLabel={opensAtLabel}
                    registrationHref={registrationHref}
                    ownBooking={ownBooking}
                />
                {availability !== 'closed' && (
                    <TypographyPreset as="p" preset="body" className="mt-3 text-muted-foreground">
                        {t.honestSeats}{availability === 'open' && ` ${t.paymentTime}`}
                    </TypographyPreset>
                )}
            </div>
        </aside>
    )
}

export interface MobileBookingBarProps {
    availability: BookingAvailability
    availabilityFresh?: boolean
    available: number
    capacity: number
    locale?: Locale
    ownBooking?: OwnBooking
    priceLabel: string
    registrationHref: string
}

export function MobileBookingBar({
    availability,
    availabilityFresh,
    available,
    capacity,
    locale = 'ru',
    ownBooking,
    priceLabel,
    registrationHref,
}: MobileBookingBarProps) {
    const t = getMessages(locale).booking
    const closed = availability === 'soldOut' || availability === 'closed'

    const hasOwnSeat =
        ownBooking?.status === 'confirmed' || ownBooking?.status === 'pending_payment'

    if ((closed || availability === 'scheduled') && !hasOwnSeat) {
        return null
    }

    return (
        <div className={`
            fixed inset-x-0 bottom-0 z-50 flex items-center justify-between gap-3 border-t
            border-input bg-card/95 px-4 pt-3 pb-[calc(12px+env(safe-area-inset-bottom))]
            backdrop-blur-lg
        `}>
            <div className="min-w-0">
                <TypographyPreset as="strong" preset="label" className="block wrap-anywhere">
                    {priceLabel}
                </TypographyPreset>
                <TypographyPreset
                    as="span"
                    preset="body"
                    className="block wrap-anywhere text-muted-foreground"
                >
                    {available} {t.seatsLeft} {t.of} {capacity}
                </TypographyPreset>
            </div>
            <div className="max-w-[70%] min-w-0">
                <BookingActions
                    availability={availability}
                    availabilityFresh={availabilityFresh}
                    locale={locale}
                    registrationHref={registrationHref}
                    ownBooking={ownBooking}
                />
            </div>
        </div>
    )
}
