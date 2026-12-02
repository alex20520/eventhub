import type { VariantProps } from 'class-variance-authority'
import type * as React from 'react'

import { ChevronLeftIcon, ChevronRightIcon } from 'lucide-react'
import Link from 'next/link'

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

const paginationTextClass = 'hidden sm:block'

function PaginationPrevious({
    className,
    text = 'Previous',
    ...props
}: React.ComponentProps<typeof PaginationLink> & { text?: string }) {
    return (
        <PaginationLink
            aria-label={text}
            size="default"
            className={cn('pl-2!', className)}
            {...props}
        >
            <ChevronLeftIcon aria-hidden="true" />
            <span className={paginationTextClass}>{text}</span>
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
            size="default"
            className={cn('pr-2!', className)}
            {...props}
        >
            <span className={paginationTextClass}>{text}</span>
            <ChevronRightIcon aria-hidden="true" />
        </PaginationLink>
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
