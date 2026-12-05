import { cn } from '@repo/core/cn'
import { Skeleton } from '@repo/core/skeleton'
import { typographyPresetVariants } from '@repo/core/typography/preset-variants'

export default function RootLoading() {
    return (
        <div
            className={cn(
                typographyPresetVariants({ preset: 'body' }),
                'flex size-full flex-col items-center justify-center gap-4 p-8',
            )}
            aria-busy="true"
        >
            <Skeleton
                className={cn(
                    typographyPresetVariants({ preset: 'section-title' }),
                    'h-lh w-full max-w-48',
                )}
            />
            <Skeleton className="h-lh w-full max-w-96" />
            <Skeleton className="h-lh w-full max-w-80" />
        </div>
    )
}
