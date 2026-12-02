import type { Meta, StoryObj } from '@storybook/nextjs-vite'

import { expect } from 'storybook/test'

import {
    BookingPanel,
    MobileBookingBar,
} from '@/[locale]/(public)/events/[id]/_components/booking-panel'

const meta = {
    component: BookingPanel,
    title: 'EventHub/Мероприятие/Панель записи',
    args: {
        availability: 'open',
        available: 7,
        capacity: 800,
        registrationHref: '/ru/events/1/registration',
        priceLabel: '4 900 ₽',
    },
} satisfies Meta<typeof BookingPanel>

export default meta

type Story = StoryObj<typeof meta>

export const Open: Story = {
    name: 'Запись открыта',
    play: async ({ canvas }) => {
        await expect(canvas.getByText('7 свободно')).toBeVisible()
        await expect(canvas.getByText('из 800')).toBeVisible()
        await expect(canvas.getByRole('link', { name: 'Записаться' })).toHaveAttribute(
            'href',
            '/ru/events/1/registration',
        )
        await expect(canvas.getByRole('link', { name: 'Записать коллег' })).toBeVisible()
    },
}

export const Free: Story = {
    name: 'Бесплатное мероприятие',
    args: { availability: 'free', priceLabel: 'Бесплатно' },
    play: async ({ canvas }) => {
        await expect(canvas.getByText('Бесплатно')).toBeVisible()
        await expect(canvas.getByText('вход свободный')).toBeVisible()
    },
}

export const LowAvailability: Story = {
    name: 'Последнее место',
    args: { availability: 'free', available: 1, capacity: 60, priceLabel: 'Бесплатно' },
    play: async ({ canvas }) => {
        await expect(canvas.getByText('1 свободно')).toBeVisible()
        await expect(canvas.getByText('из 60')).toBeVisible()
    },
}

export const SoldOut: Story = {
    name: 'Мест нет',
    args: { availability: 'soldOut', available: 0 },
    play: async ({ canvas }) => {
        await expect(canvas.getByText('Мест нет')).toBeVisible()
        await expect(canvas.getByText('Запись завершена')).toBeVisible()
        await expect(canvas.queryByRole('link', { name: 'Записаться' })).not.toBeInTheDocument()
    },
}

export const ClosedOverflow: Story = {
    name: 'Запись закрыта при конфликте вместимости',
    args: { availability: 'closed', available: 0 },
    play: async ({ canvas }) => {
        await expect(canvas.getByText('Запись завершена')).toBeVisible()
        await expect(canvas.getByText(/Существующие записи сохранены/)).toBeVisible()
        await expect(canvas.queryByRole('link', { name: 'Записаться' })).not.toBeInTheDocument()
    },
}

export const English: Story = {
    name: 'Английский интерфейс',
    args: { locale: 'en', priceLabel: '4,900 ₽' },
    play: async ({ canvas }) => {
        await expect(canvas.getByText('7 left')).toBeVisible()
        await expect(canvas.getByRole('link', { name: 'Register' })).toBeVisible()
    },
}

export const MobileBar: StoryObj<typeof MobileBookingBar> = {
    name: 'Мобильная панель записи',
    parameters: { layout: 'fullscreen' },
    render: (args) => (
        <div className="min-h-dvh pb-[calc(82px+env(safe-area-inset-bottom))]">
            <div className="eventhub-container grid min-h-dvh content-start gap-4 py-6">
                <h1 className="font-display text-2xl">Frontend Meetup</h1>
                <p>Встреча фронтенд-разработчиков.</p>
            </div>
            <MobileBookingBar {...args} />
        </div>
    ),
    args: {
        availability: 'open',
        available: 7,
        capacity: 800,
        registrationHref: '/ru/events/1/registration',
        priceLabel: '4 900 ₽',
    },
    play: async ({ canvas }) => {
        await expect(canvas.getByRole('link', { name: 'Записаться' })).toBeVisible()
        await expect(canvas.getByText('7 свободно из 800')).toBeVisible()
    },
}
