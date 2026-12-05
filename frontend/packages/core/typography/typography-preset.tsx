import type { VariantProps } from 'class-variance-authority'
import type { ComponentPropsWithRef } from 'react'

import { cn } from '@repo/core/cn'
import { typographyPresetVariants } from '@repo/core/typography/preset-variants'
import { createElement } from 'react'

type TypographyTag =
    | 'article'
    | 'code'
    | 'dd'
    | 'div'
    | 'dt'
    | 'h1'
    | 'h2'
    | 'h3'
    | 'h4'
    | 'h5'
    | 'h6'
    | 'label'
    | 'p'
    | 'section'
    | 'span'
    | 'strong'
    | 'td'
    | 'th'

export type TypographyPresetName = NonNullable<
    VariantProps<typeof typographyPresetVariants>['preset']
>

export type TypographyPresetProps<Tag extends TypographyTag> = ComponentPropsWithRef<Tag> & {
    as: Tag
    preset: TypographyPresetName
}

export function TypographyPreset<Tag extends TypographyTag>({
    as,
    className,
    preset,
    ...props
}: TypographyPresetProps<Tag>) {
    return createElement(as, {
        ...props,
        className: cn(typographyPresetVariants({ preset }), className),
        'data-typography-preset': preset,
    })
}
