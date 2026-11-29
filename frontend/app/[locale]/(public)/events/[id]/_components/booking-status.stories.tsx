import type { Meta, StoryObj } from '@storybook/nextjs-vite'

import { expect } from 'storybook/test'

import { BookingStatus } from '@/[locale]/(public)/events/[id]/_components/booking-status'

const meta = {
    component: BookingStatus,
    title: 'EventHub/Мероприятие/Состояние записи',
    args: {
        registration: 'pendingPayment',
    },
} satisfies Meta<typeof BookingStatus>

export default meta

type Story = StoryObj<typeof meta>

export const PendingPayment: Story = {
    name: 'Ожидание оплаты',
    args: {
        details: { holdUntil: '18:47 МСК' },
        payment: 'processing',
        registration: 'pendingPayment',
    },
    play: async ({ canvas }) => {
        await expect(canvas.getByText('Ожидает оплаты')).toBeVisible()
        await expect(canvas.getByText('Место зарезервировано до 18:47 МСК')).toBeVisible()
        await expect(canvas.getByText('Подтверждаем оплату')).toBeVisible()
        await expect(canvas.getByText(/результат появится в кабинете/)).toBeVisible()
    },
}

export const PaymentProcessing: Story = {
    name: 'Подтверждение оплаты',
    args: {
        details: { holdUntil: '18:47 МСК' },
        payment: 'processing',
        registration: 'pendingPayment',
    },
    play: async ({ canvas }) => {
        await expect(canvas.getByText('Подтверждаем оплату')).toBeVisible()
        await expect(canvas.getByText(/результат появится в кабинете/)).toBeVisible()
    },
}

export const ConfirmedPaid: Story = {
    name: 'Оплаченное место подтверждено',
    args: {
        payment: 'paid',
        registration: 'confirmed',
    },
    play: async ({ canvas }) => {
        await expect(canvas.getByText('Место подтверждено')).toBeVisible()
        await expect(canvas.getByText('Оплата принята')).toBeVisible()
    },
}

export const FreeConfirmed: Story = {
    name: 'Бесплатная запись подтверждена',
    args: {
        registration: 'free',
    },
    play: async ({ canvas }) => {
        await expect(canvas.getByText('Запись подтверждена')).toBeVisible()
        await expect(canvas.getByText(/подтверждение отправлено на email/i)).toBeVisible()
    },
}

export const Expired: Story = {
    name: 'Срок брони истёк',
    args: {
        payment: 'refundPending',
        registration: 'expired',
    },
    play: async ({ canvas }) => {
        await expect(canvas.getByText('Бронь истекла')).toBeVisible()
        await expect(canvas.getByText(/возврат запущен автоматически/i)).toBeVisible()
    },
}

export const CancelledWithRefund: Story = {
    name: 'Запись отменена с возвратом',
    args: {
        details: { cancelledAt: '10.12.2026', moneyResult: 'полный возврат' },
        payment: 'refundPending',
        registration: 'cancelled',
    },
    play: async ({ canvas }) => {
        await expect(canvas.getByText('Запись отменена')).toBeVisible()
        await expect(canvas.getByText('Отменено 10.12.2026 · полный возврат')).toBeVisible()
    },
}

export const Refunded: Story = {
    name: 'Оплата возвращена',
    args: {
        details: { cancelledAt: '10.12.2026', moneyResult: 'полный возврат' },
        payment: 'refunded',
        registration: 'cancelled',
    },
    play: async ({ canvas }) => {
        await expect(canvas.getByText('Оплата возвращена')).toBeVisible()
    },
}

export const NoRefund: Story = {
    name: 'Отмена без возврата',
    args: {
        details: { cancelledAt: '14.12.2026', moneyResult: 'без возврата' },
        payment: 'noRefund',
        registration: 'cancelled',
    },
    play: async ({ canvas }) => {
        await expect(canvas.getByText('Без возврата')).toBeVisible()
        await expect(canvas.getByText(/менее чем за 24 часа/)).toBeVisible()
    },
}
