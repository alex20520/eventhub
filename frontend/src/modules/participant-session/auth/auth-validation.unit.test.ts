import type { Locale } from '#/i18n/messages'

import { zCreateSessionBody, zRequestEmailCodeBody } from '@repo/api/schemas'
import { expect, it } from 'vitest'

import { getMessages } from '#/i18n/messages'
import {
    createCodeSchema,
    createEmailSchema,
} from '#/modules/participant-session/auth/auth-validation'

it.each<Locale>(['ru', 'en'])('email: различает required и invalid на %s', (locale) => {
    const labels = getMessages(locale).auth
    const schema = createEmailSchema(labels)

    const required = schema.safeParse({ email: '' })
    expect(required.success).toBe(false)
    expect(required.error?.issues[0]?.message).toBe(labels.emailRequired)
    expect(required.error?.issues[0]?.path).toStrictEqual(['email'])

    const whitespace = schema.safeParse({ email: '   ' })
    expect(whitespace.success).toBe(false)
    expect(whitespace.error?.issues[0]?.message).toBe(labels.emailRequired)

    const invalid = schema.safeParse({ email: 'not-an-email' })
    expect(invalid.success).toBe(false)
    expect(invalid.error?.issues[0]?.message).toBe(labels.emailInvalid)
})

it('email: повторяет contract-правила generated-схемы без локального regex', () => {
    const schema = createEmailSchema(getMessages('en').auth)
    const candidates = [
        'user@example.com',
        'user@example',
        'user..name@example.com',
        '.user@example.com',
        'user@-example.com',
        'user@example..com',
        "o'connor@example.com",
        'first.last+tag@example.com',
        '"john doe"@example.com',
        'John Doe <john@example.com>',
        ' user@example.com ',
        'user name@example.com',
        'user@[192.168.1.1]',
        `${'a'.repeat(242)}@example.com`,
        `${'a'.repeat(243)}@example.com`,
    ]

    for (const address of candidates) {
        expect(schema.safeParse({ email: address }).success).toBe(
            zRequestEmailCodeBody.safeParse({ email: address }).success,
        )
    }
})

it('email: сохраняет исходное значение без trim и нормализации', () => {
    const schema = createEmailSchema(getMessages('en').auth)

    for (const address of [
        "o'connor@example.com",
        'first.last+tag@example.com',
        `${'a'.repeat(242)}@example.com`,
    ]) {
        expect(schema.parse({ email: address }).email).toBe(address)
    }
})

it.each<Locale>(['ru', 'en'])('code: различает required и invalid на %s', (locale) => {
    const labels = getMessages(locale).auth
    const schema = createCodeSchema(labels)

    const required = schema.safeParse({ code: '' })
    expect(required.success).toBe(false)
    expect(required.error?.issues[0]?.message).toBe(labels.codeRequired)
    expect(required.error?.issues[0]?.path).toStrictEqual(['code'])

    const invalid = schema.safeParse({ code: '12345' })
    expect(invalid.success).toBe(false)
    expect(invalid.error?.issues[0]?.message).toBe(labels.codeInvalid)
})

it('code: повторяет contract из шести цифр и сохраняет ведущий ноль', () => {
    const schema = createCodeSchema(getMessages('en').auth)

    for (const code of ['1', '12345', '1234567', '12345a', '１２３４５６', '123 56']) {
        expect(schema.safeParse({ code }).success).toBe(false)
        expect(zCreateSessionBody.safeParse({ email: 'x@y.z', code }).success).toBe(false)
    }

    expect(schema.safeParse({ code: '123456' }).success).toBe(true)
    expect(schema.parse({ code: '012345' }).code).toBe('012345')
})
