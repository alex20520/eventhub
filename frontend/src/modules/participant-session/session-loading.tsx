import { Spinner } from '@repo/core/spinner'

export function SessionLoading({ label }: { label: string }) {
    return (
        <div role="status" aria-label={label} className="grid min-h-24 place-items-center">
            <Spinner className="size-5 text-muted-foreground" />
        </div>
    )
}
