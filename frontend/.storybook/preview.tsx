import type { Preview } from '@storybook/nextjs-vite'

import { ThemeDecorator } from './theme-decorator'

import '../src/styles/globals.css'

const preview: Preview = {
    decorators: [
        (Story, { globals }) => (
            <ThemeDecorator theme={globals.theme === 'dark' ? 'dark' : 'light'}>
                <Story />
            </ThemeDecorator>
        ),
    ],
    globalTypes: {
        theme: {
            description: 'EventHub v3 theme',
            toolbar: {
                icon: 'mirror',
                items: [
                    { title: 'Light', value: 'light' },
                    { title: 'Dark', value: 'dark' },
                ],
                title: 'Theme',
            },
        },
    },
    initialGlobals: {
        theme: 'light',
    },
    parameters: {
        controls: {
            expanded: true,
            matchers: {
                color: /(background|color)$/i,
                date: /Date$/i,
            },
        },
        tags: ['autodocs'],
        docs: {
            toc: true,
            codePanel: true,
        },
        layout: 'centered',
    },
}

export default preview
