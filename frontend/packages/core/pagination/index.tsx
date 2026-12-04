import type { VariantProps } from 'class-variance-authority'
import type * as React from 'react'

import { ChevronLeftIcon, ChevronRightIcon } from 'lucide-react'
import Link from 'next/link'
import { Fragment } from 'react'

import { buttonVariants } from '../button/variants'
import { cn } from '../cn'

function Pagination({ className, ...props }: React.ComponentProps<'nav'>) {
    return (
        <nav
            aria-label="pagination"
            data-slot="pagination"
            className={cn('mx-auto flex w-full justify-center', className)}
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

export function NumberedPagination({
    hrefForPage,
    label,
    nextLabel,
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
    pageLabel: (page: number) => string
}) {
    if (totalPages === 0 || (totalPages === 1 && page === 1)) {
        return null
    }

    const start = Math.max(1, Math.min(page - 1, totalPages - 2))
    const numbers = [1, start, start + 1, start + 2, totalPages]
    const pages = [...new Set(numbers.filter((n) => n <= totalPages))]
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
                        />
                    </PaginationItem>
                )}
                {pages.map((number, index) => {
                    const previous = pages[index - 1]
                    return (
                        <Fragment key={number}>
                            {previous !== undefined && number - previous > 1 && (
                                <PaginationItem aria-hidden="true">
                                    <span className="px-1">…</span>
                                </PaginationItem>
                            )}
                            <PaginationItem>
                                <PaginationLink
                                    href={hrefForPage(number)}
                                    aria-label={pageLabel(number)}
                                    isActive={number === page}
                                    className="min-h-11 min-w-11"
                                    prefetch={prefetch}
                                >
                                    {number}
                                </PaginationLink>
                            </PaginationItem>
                        </Fragment>
                    )
                })}
                {page < totalPages && (
                    <PaginationItem>
                        <PaginationNext
                            text={nextLabel}
                            href={hrefForPage(page + 1)}
                            rel="next"
                            prefetch={prefetch}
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
