import { zRegistrationCreateRequest } from '@repo/api/schemas'
import { describe, expect, it } from 'vitest'

import { getMessages } from '#/i18n/messages'
import {
    createRegistrationFormSchema,
    findDuplicateParticipantIndexes,
    normalizeRegistrationEmail,
} from '@/[locale]/(public)/events/[id]/registration/_components/registration-validation'

const labels = getMessages('ru').registration
const participant = { name: 'Иван Петров', email: 'member@example.org' }
const email254 = `${'a'.repeat(64)}@${'b'.repeat(63)}.${'c'.repeat(63)}.${'d'.repeat(61)}`

function fieldMessage(field: 'email' | 'name', value: unknown): string | undefined {
    const result = createRegistrationFormSchema(labels).safeParse({
        eventId: 'event',
        participants: [{ ...participant, [field]: value }],
    })

    return result.success
        ? undefined
        : result.error.issues.find((issue) => issue.path.join('.') === `participants.0.${field}`)
              ?.message
}

describe('Локальная валидация полей участника', () => {
    it.each(['', ' ', '\t\n\r', '\u00A0'])('отклоняет пустое после trim имя %j', (value) => {
        expect(fieldMessage('name', value)).toBe(labels.nameRequired)
    })

    it.each([
        { title: 'один символ', accepted: true, value: 'Я' },
        { title: '199 символов', accepted: true, value: 'Я'.repeat(199) },
        { title: '200 символов', accepted: true, value: 'Я'.repeat(200) },
        { title: '201 символ', accepted: false, value: 'Я'.repeat(201) },
        {
            title: '200 символов с внешними пробелами',
            accepted: true,
            value: ` ${'Я'.repeat(198)} `,
        },
        {
            title: '201 символ с внешними пробелами',
            accepted: false,
            value: ` ${'Я'.repeat(199)} `,
        },
        { title: 'внешние пробелы', accepted: true, value: '  Иван Петров  ' },
        { title: 'нулевой байт', accepted: false, value: 'Иван\0Петров' },
        { title: 'null', accepted: false, value: null },
        { title: 'undefined', accepted: false, value: undefined },
        { title: 'число', accepted: false, value: 42 },
        { title: 'объект', accepted: false, value: { name: 'Иван' } },
        { title: 'массив', accepted: false, value: ['Иван'] },
    ])('согласует имя с generated-контрактом: $title', ({ accepted, value }) => {
        expect(fieldMessage('name', value)).toBe(accepted ? undefined : labels.nameInvalid)
        expect(
            zRegistrationCreateRequest.safeParse({
                eventId: 'event',
                participants: [{ ...participant, name: value }],
            }).success,
        ).toBe(accepted)
    })

    it.each(['', ' ', '\t\n\r', '\u00A0'])('отклоняет пустой после trim email %j', (value) => {
        expect(fieldMessage('email', value)).toBe(labels.emailRequired)
    })

    it.each([
        { title: 'обычный адрес', accepted: true, value: participant.email },
        { title: 'внешние пробелы', accepted: true, value: '  member@example.org  ' },
        { title: 'quoted local-part', accepted: true, value: '  "team@office"@example.org  ' },
        { title: 'пустые кавычки', accepted: false, value: '""@example.org' },
        { title: 'кавычки с пробелом', accepted: false, value: '"team office"@example.org' },
        { title: 'доменный литерал IPv6', accepted: false, value: 'user@[IPv6:2001:db8::1]' },
        { title: 'не-ASCII локальная часть', accepted: false, value: 'юзер@example.org' },
        {
            title: 'локальная часть больше 64',
            accepted: false,
            value: `${'a'.repeat(65)}@example.org`,
        },
        { title: 'метка домена больше 63', accepted: false, value: `a@${'b'.repeat(64)}.org` },
        { title: 'цифровой TLD', accepted: false, value: 'a@123.456' },
        { title: 'внутренние дефисы в домене', accepted: true, value: 'a@foo--bar.org' },
        { title: 'punycode-домен', accepted: true, value: 'a@xn--e1afmkfd.xn--p1ai' },
        { title: 'NBSP по краям', accepted: false, value: '\u00A0member@example.org\u00A0' },
        { title: 'form feed по краям', accepted: false, value: '\fmember@example.org\f' },
        { title: 'BOM по краям', accepted: false, value: '\uFEFFmember@example.org\uFEFF' },
        { title: 'таб/CR/LF по краям', accepted: true, value: '\tmember@example.org\r\n' },
        { title: 'vertical tab по краям', accepted: true, value: '\vmember@example.org\v' },
        { title: '253 символа', accepted: true, value: email254.slice(1) },
        { title: '254 символа', accepted: true, value: email254 },
        { title: '255 символов', accepted: false, value: `${email254}d` },
        {
            title: '254 символа с внешними пробелами',
            accepted: true,
            value: ` ${email254.slice(2)} `,
        },
        { title: '255 символов с внешним пробелом', accepted: false, value: ` ${email254}` },
        { title: 'нет разделителя', accepted: false, value: 'member.example.org' },
        { title: 'пустой local-part', accepted: false, value: '@example.org' },
        { title: 'двойная точка', accepted: false, value: 'team..office@example.org' },
        { title: 'нет доменной зоны', accepted: false, value: 'team@example' },
        { title: 'внутренний пробел', accepted: false, value: 'team office@example.org' },
        { title: 'нулевой байт в local-part', accepted: false, value: 'team\0office@example.org' },
        { title: 'нулевой байт в кавычках', accepted: false, value: '"team\0office"@example.org' },
        { title: 'нулевой байт в домене', accepted: false, value: 'team@example.org\0' },
        { title: 'null', accepted: false, value: null },
        { title: 'undefined', accepted: false, value: undefined },
        { title: 'число', accepted: false, value: 42 },
        { title: 'объект', accepted: false, value: { email: participant.email } },
        { title: 'массив', accepted: false, value: [participant.email] },
    ])('согласует email с generated-контрактом: $title', ({ accepted, value }) => {
        expect(fieldMessage('email', value)).toBe(accepted ? undefined : labels.emailInvalid)
        expect(
            zRegistrationCreateRequest.safeParse({
                eventId: 'event',
                participants: [{ ...participant, email: value }],
            }).success,
        ).toBe(accepted)
    })
})

describe('Нормализация и повторы email участников', () => {
    it('возвращает локализованные duplicate issues по путям участников', () => {
        const result = createRegistrationFormSchema(labels).safeParse({
            eventId: 'event',
            participants: [
                { name: 'First', email: 'one@example.org' },
                { name: 'Second', email: ' ONE@example.org ' },
                { name: 'Third', email: 'other@example.org' },
                { name: 'Fourth', email: 'one@example.org' },
            ],
        })

        expect(result.success).toBe(false)

        if (result.success) {
            return
        }

        expect(
            result.error.issues
                .filter((issue) => issue.message === labels.emailDuplicate)
                .map((issue) => issue.path.join('.')),
        ).toStrictEqual(['participants.0.email', 'participants.1.email', 'participants.3.email'])
    })

    it('совпадает с backend trim и ASCII-only lowercase', () => {
        expect(normalizeRegistrationEmail('  "Team@Office"@Example.ORG  ')).toBe(
            '"team@office"@example.org',
        )
        expect(normalizeRegistrationEmail('\u00A0Team@Example.org\u00A0')).toBe(
            '\u00A0team@example.org\u00A0',
        )
        expect(normalizeRegistrationEmail('ТЕАМ@Example.org')).toBe('ТЕАМ@example.org')
    })

    it('находит все строки валидных duplicate sets and ignores invalid email values', () => {
        expect(
            findDuplicateParticipantIndexes([
                { email: '  "Team@Office"@Example.ORG  ' },
                { email: '"team@office"@example.org' },
                { email: 'distinct@example.org' },
                { email: 'team..office@example.org' },
                { email: '' },
            ]),
        ).toStrictEqual([[0, 1]])
    })
})
