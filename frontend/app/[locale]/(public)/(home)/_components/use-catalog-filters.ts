'use client'

import type { Locale } from '#/i18n/messages'
import type {
    CatalogSearch,
    CatalogValues,
} from '@/[locale]/(public)/(home)/_components/catalog-query'

import { useRouter } from 'next/navigation'
import { useEffect, useRef, useState, useTransition } from 'react'

import { localizedPath } from '#/i18n/paths'
import { navigation } from '#/navigation/routes'
import {
    catalogHref,
    catalogValues,
    editableParams,
} from '@/[locale]/(public)/(home)/_components/catalog-query'

const dateDebounceMs = 600
const searchDebounceMs = 350

/**
 * Catalog filter state, its pending request and the URL synchronization. The toolbar only renders
 * the values and binds these handlers.
 */
export function useCatalogFilters(locale: Locale, search: CatalogSearch) {
    const router = useRouter()
    const [pending, startTransition] = useTransition()
    const [values, setValues] = useState(() => catalogValues(search))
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

            setRequestedValues(null)
        }
    }

    function cancelUpdate() {
        if (timer.current === null) {
            return
        }

        clearTimeout(timer.current)
        timer.current = null
    }

    useEffect(() => cancelUpdate, [])
    useEffect(() => {
        if (requestedValues === null) {
            cancelUpdate()
        }
    }, [signature, requestedValues])

    const invalidRange =
        values.date_from !== '' && values.date_to !== '' && values.date_from > values.date_to

    function apply(next: CatalogValues) {
        cancelUpdate()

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

        const href = catalogHref(localizedPath(navigation.catalog.href, locale), search, next)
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
        cancelUpdate()

        // Calendar choices settle automatically; typed dates wait for blur or Enter.
        if (!typingDate.current) {
            timer.current = setTimeout(() => apply(next), dateDebounceMs)
        }
    }

    function changeQuery(query: string) {
        const next = { ...values, query }
        setValues(next)
        cancelUpdate()
        timer.current = setTimeout(() => apply(next), searchDebounceMs)
    }

    function dateKeyDown(event: React.KeyboardEvent<HTMLInputElement>) {
        if (/^\d$/.test(event.key) || event.key === 'Backspace' || event.key === 'Delete') {
            typingDate.current = true
            cancelUpdate()
        }

        if (event.key === 'Enter') {
            event.preventDefault()
            typingDate.current = false
            apply(values)
        }
    }

    function dateBlur() {
        typingDate.current = false
        apply(values)
    }

    return {
        changeDate,
        changeFilter,
        dateBlur,
        dateKeyDown,
        form,
        hasUnappliedChanges: editableParams.some(
            (name) => values[name] !== catalogValues(search)[name],
        ),
        invalidRange,
        pending,
        changeQuery,
        submitQuery: () => apply(values),
        values,
    }
}
