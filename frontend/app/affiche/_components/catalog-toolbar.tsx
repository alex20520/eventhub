'use client'

import type { EventCatalogFilters } from '@repo/api'

import type { Locale } from '#/i18n/messages'
import type { CatalogSearch, CatalogValues } from './catalog-query'

import { Button } from '@repo/core/button'
import { Input } from '@repo/core/input'
import { LoaderCircleIcon, SearchIcon, SlidersHorizontalIcon } from 'lucide-react'
import { useRouter } from 'next/navigation'
import { useEffect, useRef, useState, useSyncExternalStore, useTransition } from 'react'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { ClassificationFilter } from '@/affiche/_components/classification-filter'

import { catalogHref, catalogValues, editableParams } from './catalog-query'
import { CatalogShare } from './catalog-share'

const subscribeToHydration = () => () => undefined

export function CatalogToolbar({
    filters,
    locale,
    search,
    totalItems,
}: {
    filters: EventCatalogFilters
    locale: Locale
    search: CatalogSearch
    totalItems: number
}) {
    const labels = getMessages(locale).catalog
    const router = useRouter()
    const [pending, startTransition] = useTransition()
    // Initial HTML can expose controls before React attaches their handlers.
    const hydrated = useSyncExternalStore(
        subscribeToHydration,
        () => true,
        () => false,
    )
    const [expanded, setExpanded] = useState(false)
    const [values, setValues] = useState(() => catalogValues(search))
    const [query, setQuery] = useState(values.query)
    const [requestedValues, setRequestedValues] = useState<CatalogValues | null>(null)
    const signature = JSON.stringify(search)
    const [previousSearch, setPreviousSearch] = useState(signature)
    const timer = useRef<ReturnType<typeof setTimeout> | null>(null)
    const typingDate = useRef(false)
    const form = useRef<HTMLFormElement>(null)

    if (previousSearch !== signature) {
        const next = catalogValues(search)
        setPreviousSearch(signature)

        // Keep edits made while our previous request was loading.
        if (
            !requestedValues ||
            editableParams.some((name) => requestedValues[name] !== next[name])
        ) {
            setValues(next)

            if (values.query !== next.query) {
                setQuery(next.query)
            }

            setRequestedValues(null)
        }
    }

    function cancelDateUpdate() {
        if (timer.current === null) {
            return
        }

        clearTimeout(timer.current)
        timer.current = null
    }

    useEffect(() => cancelDateUpdate, [])
    useEffect(() => {
        if (requestedValues === null) {
            cancelDateUpdate()
        }
    }, [signature, requestedValues])

    const invalidRange =
        values.date_from !== '' && values.date_to !== '' && values.date_from > values.date_to

    function apply(next: CatalogValues) {
        cancelDateUpdate()

        if (form.current && !form.current.checkValidity()) {
            return
        }

        if (next.date_from && next.date_to && next.date_from > next.date_to) {
            return
        }

        const applied = requestedValues ?? catalogValues(search)

        if (editableParams.every((name) => applied[name] === next[name])) {
            return
        }

        const href = catalogHref(localizedPath('/affiche', locale), search, next)
        setRequestedValues(next)
        startTransition(() => router.push(href, { scroll: false }))
    }

    function changeFilter(name: keyof CatalogValues, value: string) {
        const next = { ...values, [name]: value }
        setValues(next)
        apply(next)
    }

    function changeDate(name: 'date_from' | 'date_to', value: string) {
        const next = { ...values, [name]: value }
        setValues(next)
        cancelDateUpdate()

        // Calendar choices settle automatically; typed dates wait for blur or Enter.
        if (!typingDate.current) {
            timer.current = setTimeout(() => apply(next), 600)
        }
    }
    return (
        <>
            <form
                ref={form}
                action={localizedPath('/affiche', locale)}
                method="get"
                role="search"
                aria-busy={pending}
                className={`
                    relative z-2 mb-8 rounded-md border border-border bg-card p-3
                    md:rounded-lg md:p-4.5 md:shadow-sm
                `}
                onSubmit={(event) => {
                    event.preventDefault()
                    const next = { ...values, query }
                    setValues(next)
                    apply(next)
                }}
            >
                <div className="flex gap-2.5" data-catalog-search-row="">
                    <label className="relative min-w-0 flex-1" htmlFor="catalog-search">
                        <span className="sr-only">{labels.search}</span>
                        <SearchIcon aria-hidden="true" className={`
                            pointer-events-none absolute top-4 left-4 z-1 size-4.5
                            text-muted-foreground
                        `} />
                        <Input
                            className="pl-11"
                            id="catalog-search"
                            name="query"
                            type="search"
                            placeholder={labels.searchPlaceholder}
                            value={query}
                            disabled={!hydrated}
                            onChange={(event) => setQuery(event.target.value)}
                        />
                    </label>
                    <Button
                        aria-controls="catalog-filter-fields"
                        aria-expanded={expanded}
                        aria-label={labels.filters}
                        title={labels.filters}
                        className={`
                            w-12 px-0
                            md:hidden
                        `}
                        disabled={!hydrated}
                        type="button"
                        variant="outline"
                        onClick={() => setExpanded((value) => !value)}
                    >
                        <SlidersHorizontalIcon aria-hidden="true" className="size-4.5" />
                    </Button>
                    <Button disabled={!hydrated} type="submit">
                        {labels.search}
                    </Button>
                </div>
                <div id="catalog-filter-fields" data-expanded={expanded} className={`
                    mt-3.5 hidden grid-cols-1 items-end gap-3 border-t border-border pt-3.5
                    data-[expanded=true]:grid
                    md:mt-4 md:grid md:grid-cols-2 md:pt-4
                    min-[70.0625rem]:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(0,1.35fr)_auto]
                `}>
                    {(['city', 'topic'] as const).map((kind) => {
                        const selected = values[kind]
                        return (
                            <ClassificationFilter
                                key={kind}
                                kind={kind}
                                label={labels[kind]}
                                allLabel={kind === 'city' ? labels.allCities : labels.allTopics}
                                selected={selected}
                                choices={kind === 'city' ? filters.cities : filters.topics}
                                disabled={!hydrated}
                                onChange={(value) => changeFilter(kind, value)}
                            />
                        )
                    })}
                    <fieldset className="min-w-0">
                        <legend className="mb-1 text-xs font-bold">{labels.dates}</legend>
                        <div className="grid grid-cols-2 gap-2">
                            {(['date_from', 'date_to'] as const).map((name) => (
                                <Input
                                    key={name}
                                    aria-label={name === 'date_from' ? labels.from : labels.to}
                                    className="px-2"
                                    value={values[name]}
                                    name={values[name] === '' ? undefined : name}
                                    type="date"
                                    min="0001-01-01"
                                    max="9999-12-31"
                                    aria-invalid={invalidRange || undefined}
                                    aria-describedby={
                                        invalidRange ? 'catalog-date-error' : undefined
                                    }
                                    disabled={!hydrated}
                                    onChange={(event) => changeDate(name, event.target.value)}
                                    onKeyDown={(event) => {
                                        if (
                                            /^\d$/.test(event.key) ||
                                            event.key === 'Backspace' ||
                                            event.key === 'Delete'
                                        ) {
                                            typingDate.current = true
                                            cancelDateUpdate()
                                        }

                                        if (event.key === 'Enter') {
                                            event.preventDefault()
                                            typingDate.current = false
                                            apply(values)
                                        }
                                    }}
                                    onBlur={() => {
                                        typingDate.current = false
                                        apply(values)
                                    }}
                                />
                            ))}
                        </div>
                    </fieldset>
                    <label className={`
                        flex min-h-10 items-center gap-2 px-1 text-sm
                        md:min-h-8
                        min-[70.0625rem]:min-h-12
                    `}>
                        <input
                            className="size-4.5 shrink-0 accent-primary"
                            disabled={!hydrated}
                            checked={values.available_only === 'true'}
                            name="available_only"
                            type="checkbox"
                            value="true"
                            onChange={(event) =>
                                changeFilter('available_only', event.target.checked ? 'true' : '')
                            }
                        />
                        {labels.availableOnly}
                    </label>
                </div>
                {invalidRange ? (
                    <p
                        className="mt-3 text-sm text-destructive"
                        id="catalog-date-error"
                        role="alert"
                    >
                        {labels.invalidDates}
                    </p>
                ) : null}
                {pending ? (
                    <>
                        <span className="sr-only" role="status">
                            {labels.loading}
                        </span>
                        <span
                            aria-hidden="true"
                            className="absolute right-2 bottom-1 text-muted-foreground"
                        >
                            <LoaderCircleIcon className="size-3 animate-spin" />
                        </span>
                    </>
                ) : null}
                {Object.entries(search)
                    .filter(
                        ([key]) => !editableParams.some((name) => name === key) && key !== 'page',
                    )
                    .flatMap(([key, value]) => {
                        const entries = typeof value === 'string' ? [value] : (value ?? [])
                        return entries.map((item, index) => (
                            <input
                                // Repeated query parameters can have identical values.
                                // eslint-disable-next-line react/no-array-index-key
                                key={`${key}:${index}`}
                                type="hidden"
                                name={key}
                                value={item}
                            />
                        ))
                    })}
            </form>
            <div
                className="relative mb-5 flex flex-wrap items-center justify-end gap-x-2 gap-y-1"
                data-catalog-results-toolbar=""
            >
                <p className="text-sm text-muted-foreground">
                    {labels.found}: {totalItems}
                </p>
                <CatalogShare
                    key={signature}
                    locale={locale}
                    disabled={
                        !hydrated ||
                        pending ||
                        editableParams.some((name) => values[name] !== catalogValues(search)[name])
                    }
                />
            </div>
        </>
    )
}
