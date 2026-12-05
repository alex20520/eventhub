'use client'

import type { EventCatalogFilters } from '@repo/api'

import type { Locale } from '#/i18n/messages'
import type { CatalogSearch } from '@/[locale]/(public)/(home)/_components/catalog-query'

import { Button } from '@repo/core/button'
import { Input } from '@repo/core/input'
import { TypographyPreset } from '@repo/core/typography'
import { typographyPresetVariants } from '@repo/core/typography/preset-variants'
import { LoaderCircleIcon, SearchIcon, SlidersHorizontalIcon } from 'lucide-react'
import { useState, useSyncExternalStore } from 'react'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { navigation } from '#/navigation/routes'
import { editableParams } from '@/[locale]/(public)/(home)/_components/catalog-query'
import { CatalogShare } from '@/[locale]/(public)/(home)/_components/catalog-share'
import { ClassificationFilter } from '@/[locale]/(public)/(home)/_components/classification-filter'
import { useCatalogFilters } from '@/[locale]/(public)/(home)/_components/use-catalog-filters'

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
    // Initial HTML can expose controls before React attaches their handlers.
    const hydrated = useSyncExternalStore(
        subscribeToHydration,
        () => true,
        () => false,
    )
    const [expanded, setExpanded] = useState(false)
    const {
        changeDate,
        changeFilter,
        dateBlur,
        dateKeyDown,
        form,
        hasUnappliedChanges,
        invalidRange,
        pending,
        changeQuery,
        submitQuery,
        values,
    } = useCatalogFilters(locale, search)
    const signature = JSON.stringify(search)

    return (
        <>
            <form
                ref={form}
                action={localizedPath(navigation.catalog.href, locale)}
                method="get"
                role="search"
                aria-busy={pending}
                className={`
                    relative z-2 mb-4 rounded-md border border-border bg-card p-3
                    md:rounded-lg md:p-4.5 md:shadow-sm
                `}
                onSubmit={(event) => {
                    event.preventDefault()
                    submitQuery()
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
                            value={values.query}
                            disabled={!hydrated}
                            onChange={(event) => changeQuery(event.target.value)}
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
                        <legend
                            className={typographyPresetVariants({
                                preset: 'label',
                                className: 'mb-1',
                            })}
                        >
                            {labels.dates}
                        </legend>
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
                                    onKeyDown={dateKeyDown}
                                    onBlur={dateBlur}
                                />
                            ))}
                        </div>
                    </fieldset>
                    <TypographyPreset as="label" preset="body" className={`
                        flex min-h-11 items-center gap-2 px-1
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
                    </TypographyPreset>
                </div>
                {invalidRange ? (
                    <TypographyPreset
                        as="p"
                        preset="body"
                        className="mt-3 text-destructive"
                        id="catalog-date-error"
                        role="alert"
                    >
                        {labels.invalidDates}
                    </TypographyPreset>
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
                <TypographyPreset as="p" preset="body" className="text-muted-foreground">
                    {labels.found}: {totalItems}
                </TypographyPreset>
                <CatalogShare
                    key={signature}
                    locale={locale}
                    disabled={!hydrated || pending || hasUnappliedChanges}
                />
            </div>
        </>
    )
}
