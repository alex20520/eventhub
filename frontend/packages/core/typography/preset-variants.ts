import { cva } from 'class-variance-authority'

export const typographyPresetVariants = cva('', {
    variants: {
        preset: {
            'page-title': [
                'font-display text-3xl leading-(--eventhub-leading-heading) font-normal',
                'text-balance',
            ],
            'section-title': `
                font-display text-section-title-mobile leading-[1.3] font-normal text-balance
                md:text-xl
            `,
            'metric-label': 'font-sans text-sm/5 font-normal',
            'metric-value': 'font-display text-2xl/8 font-normal tabular-nums md:text-[1.875rem]/9',
            body: 'font-sans text-sm/5 font-normal',
            label: 'font-sans text-sm/5 font-bold',
            'table-cell': 'font-sans text-sm/5 font-normal',
            'table-secondary': 'font-sans text-xs/4.5 font-normal',
            'technical-value': 'font-mono [font-size:inherit] leading-[inherit] wrap-anywhere',
            'typeset-event': [
                'max-w-prose font-sans text-base/event-copy font-normal wrap-anywhere',
                '*:first:mt-0',
                '*:last:mb-0',
                '[&_a]:text-primary [&_a]:underline [&_a]:underline-offset-4',
                '[&_blockquote]:my-6 [&_blockquote]:border-l-2 [&_blockquote]:pl-4',
                '[&_code]:font-mono [&_code]:[font-size:inherit] [&_code]:leading-[inherit]',
                '[&_h2]:mt-8 [&_h2]:mb-4 [&_h2]:font-display [&_h2]:text-section-title-mobile',
                '[&_h2]:leading-[1.3] [&_h2]:font-normal',
                'md:[&_h2]:text-xl',
                '[&_h3]:mt-6 [&_h3]:mb-3 [&_h3]:font-display [&_h3]:text-lg',
                '[&_h3]:leading-[1.3] [&_h3]:font-normal',
                '[&_li+li]:mt-2',
                '[&_ol]:my-4 [&_ol]:list-decimal [&_ol]:pl-6',
                '[&_p]:my-4',
                '[&_pre]:my-6 [&_pre]:whitespace-pre-wrap',
                '[&_strong]:font-bold',
                '[&_ul]:my-4 [&_ul]:list-disc [&_ul]:pl-6',
            ],
        },
    },
})
