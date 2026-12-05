import type { VariantProps } from 'class-variance-authority'
import type * as React from 'react'

import { ChevronLeftIcon, ChevronRightIcon } from 'lucide-react'
import Link from 'next/link'
import { Fragment } from 'react'

import { buttonVariants } from '../button/variants'
import { cn } from '../cn'
import { typographyPresetVariants } from '../typography/preset-variants'

function Pagination({ className, ...props }: React.ComponentProps<'nav'>) {
    return (
        <nav
            aria-label="pagination"
            data-slot="pagination"
            className={cn(typographyPresetVariants({ preset: 'body' }), `
                    mx-auto mt-4 flex w-full justify-center
                    md:mt-8
                `, className)}
            {...props}
        />
    )
}

function PaginationContent({ className, ...props }: React.ComponentProps<'ul'>) {
    return (
        <ul
            data-slot="pagination-content"
            className={cn('flex items-center gap-1', className)}
            {...props}
        />
    )
}

function PaginationItem({ ...props }: React.ComponentProps<'li'>) {
    return <li data-slot="pagination-item" {...props} />
}

type PaginationLinkProps = Pick<VariantProps<typeof buttonVariants>, 'size'> &
    React.ComponentProps<typeof Link> & {
        isActive?: boolean
    }

function PaginationLink({ className, isActive, size = 'icon', ...props }: PaginationLinkProps) {
    return (
        <Link
            aria-current={isActive ? 'page' : undefined}
            data-slot="pagination-link"
            data-active={isActive}
            className={cn(
                buttonVariants({ variant: isActive ? 'outline' : 'ghost', size }),
                className,
            )}
            {...props}
        />
    )
}

function PaginationPrevious({
    className,
    text = 'Previous',
    ...props
}: React.ComponentProps<typeof PaginationLink> & { text?: string }) {
    return (
        <PaginationLink
            aria-label={text}
            size="icon"
            className={cn('min-h-11 min-w-11', className)}
            {...props}
        >
            <ChevronLeftIcon aria-hidden="true" />
        </PaginationLink>
    )
}

function PaginationNext({
    className,
    text = 'Next',
    ...props
}: React.ComponentProps<typeof PaginationLink> & { text?: string }) {
    return (
        <PaginationLink
            aria-label={text}
            size="icon"
            className={cn('min-h-11 min-w-11', className)}
            {...props}
        >
            <ChevronRightIcon aria-hidden="true" />
        </PaginationLink>
    )
}

function mobilePageNumbers(page: number, totalPages: number) {
    if (totalPages <= 4) {
        return Array.from({ length: totalPages }, (_, index) => index + 1)
    }

    // У конца списка оставляем последние два номера, даже если текущий в ряд не попадает.
    const isNearEnd = page >= totalPages - 2
    const middle = isNearEnd ? totalPages - 1 : Math.max(2, page)
    const numbers = [1, middle, totalPages]
    return numbers.flatMap((number, index) => {
        const previous = numbers[index - 1]
        return previous !== undefined && number - previous === 2 ? [previous + 1, number] : [number]
    })
}

export function NumberedPagination({
    hrefForPage,
    label,
    nextLabel,
    onPageChange,
    page,
    pageLabel,
    prefetch,
    previousLabel,
    totalPages,
}: {
    label: string
    nextLabel: string
    page: number
    prefetch?: boolean
    previousLabel: string
    totalPages: number
    hrefForPage: (page: number) => string
    onPageChange?: (page: number) => void
    pageLabel: (page: number) => string
}) {
    if (totalPages === 0 || (totalPages === 1 && page === 1)) {
        return null
    }

    const start = Math.max(1, Math.min(page - 1, totalPages - 2))
    const numbers = [1, start, start + 1, start + 2, totalPages]
    const pages = [...new Set(numbers.filter((n) => n <= totalPages))]
    const mobilePages = mobilePageNumbers(page, totalPages)
    const currentPageIsHidden = !mobilePages.includes(page)
    const navigateToPage = (target: number): React.ComponentProps<typeof Link>['onNavigate'] =>
        onPageChange
            ? (event) => {
                  event.preventDefault()
                  onPageChange(target)
              }
            : undefined
    const renderPages = (visiblePages: number[], className: string) =>
        visiblePages.map((number, index) => {
            const previous = visiblePages[index - 1]
            return (
                <Fragment key={number}>
                    {previous !== undefined && number - previous > 1 && (
                        <PaginationItem aria-hidden="true" className={className}>
                            <span className="px-1">…</span>
                        </PaginationItem>
                    )}
                    <PaginationItem className={className}>
                        <PaginationLink
                            href={hrefForPage(number)}
                            aria-label={pageLabel(number)}
                            isActive={number === page}
                            className="min-h-11 min-w-11"
                            prefetch={prefetch}
                            onNavigate={navigateToPage(number)}
                        >
                            {number}
                        </PaginationLink>
                    </PaginationItem>
                </Fragment>
            )
        })
    return (
        <Pagination aria-label={label}>
            <PaginationContent className="flex-wrap justify-center">
                {page > 1 && (
                    <PaginationItem>
                        <PaginationPrevious
                            text={previousLabel}
                            href={hrefForPage(Math.min(page - 1, totalPages))}
                            rel="prev"
                            prefetch={prefetch}
                            onNavigate={navigateToPage(Math.min(page - 1, totalPages))}
                        />
                    </PaginationItem>
                )}
                {renderPages(pages, 'hidden sm:list-item')}
                {renderPages(mobilePages, 'sm:hidden')}
                {currentPageIsHidden && (
                    <PaginationItem className={`
                        sr-only
                        sm:hidden
                    `}>
                        <span aria-current="page">{pageLabel(page)}</span>
                    </PaginationItem>
                )}
                {page < totalPages && (
                    <PaginationItem>
                        <PaginationNext
                            text={nextLabel}
                            href={hrefForPage(page + 1)}
                            rel="next"
                            prefetch={prefetch}
                            onNavigate={navigateToPage(page + 1)}
                        />
                    </PaginationItem>
                )}
            </PaginationContent>
        </Pagination>
    )
}

export {
    Pagination,
    PaginationContent,
    PaginationItem,
    PaginationLink,
    PaginationNext,
    PaginationPrevious,
}
