import type { Meta, StoryObj } from '@storybook/nextjs-vite'

import { Label } from '../label'
import { Input } from './input'

const meta = {
    component: Input,
    title: 'core/Input',
    argTypes: {
        type: {
            control: 'select',
            options: ['text', 'email', 'password', 'number', 'tel', 'url', 'search', 'file'],
        },
        disabled: {
            control: 'boolean',
        },
        placeholder: {
            control: 'text',
        },
    },
} satisfies Meta<typeof Input>

export default meta

type Story = StoryObj<typeof Input>

export const Default: Story = {
    args: {
        placeholder: 'Введите текст…',
    },
}

export const Email: Story = {
    args: {
        type: 'email',
        placeholder: 'email@example.com',
    },
}

export const Small: Story = {
    args: {
        size: 'sm',
        placeholder: 'Компактное поле…',
    },
}

export const Password: Story = {
    args: {
        type: 'password',
        placeholder: 'Введите пароль',
    },
}

export const Number: Story = {
    args: {
        type: 'number',
        placeholder: '0',
    },
}

export const Search: Story = {
    args: {
        type: 'search',
        placeholder: 'Поиск…',
    },
}

export const File: Story = {
    args: {
        type: 'file',
    },
}

export const Disabled: Story = {
    args: {
        placeholder: 'Недоступное поле',
        disabled: true,
    },
}

export const Invalid: Story = {
    render: () => (
        <div className="grid gap-2">
            <Label htmlFor="invalid-email">Электронная почта</Label>
            <Input
                aria-describedby="invalid-email-help"
                aria-invalid="true"
                defaultValue="wrong-email"
                id="invalid-email"
                type="email"
            />
            <p className="text-sm text-destructive" id="invalid-email-help">
                Введите адрес в формате name@company.ru.
            </p>
        </div>
    ),
}

export const WithLabel: Story = {
    render: () => (
        <div className="grid gap-2">
            <Label htmlFor="email">Электронная почта</Label>
            <Input id="email" type="email" placeholder="email@example.com" />
        </div>
    ),
}

export const WithValue: Story = {
    args: {
        defaultValue: 'Предзаполненное значение',
    },
}
