import type { MockRoute } from './mock-client'

import { afterEach, describe, expect, it, vi } from 'vitest'

describe('клиент сгенерированных моков', () => {
    afterEach(() => {
        vi.doUnmock('./codegen/mock-client-routes')
        vi.doUnmock('./mock-scenarios')
        vi.resetModules()
    })

    it('возвращает ответ первого подходящего маршрута и помечает его как мок', async () => {
        const mockRoutes = [
            {
                method: 'GET',
                pattern: /^\/pet\/findByStatus$/,
                create: () => [{ id: 1, name: 'Rex' }],
            },
            {
                method: 'GET',
                pattern: /^\/pet\/findByStatus$/,
                create: () => [{ id: 2, name: 'Second match' }],
            },
        ] satisfies MockRoute[]

        vi.doMock('./codegen/mock-client-routes', () => ({ mockRoutes }))

        const { getMockResponse } = await import('./mock-client')
        const response = await getMockResponse({
            method: 'GET',
            url: '/pet/findByStatus?status=available',
        })

        expect(response).toBeInstanceOf(Response)
        await expect(response.json()).resolves.toStrictEqual([{ id: 1, name: 'Rex' }])
        expect(response.status).toBe(200)
        expect(response.statusText).toBe('OK')
        expect(response.headers.get('x-mock-mode')).toBe('true')
    })

    it('отдаёт ответ именованного сценария раньше подходящего сгенерированного маршрута', async () => {
        const mockRoutes = [
            {
                method: 'GET',
                pattern: /^\/pet\/findByStatus$/,
                status: 200,
                create: () => [{ id: 1, name: 'Generated pet' }],
            },
        ] satisfies MockRoute[]

        vi.doMock('./codegen/mock-client-routes', () => ({ mockRoutes }))
        vi.doMock('./mock-scenarios', () => ({
            getMockScenarioRoute: () => ({
                method: 'GET',
                pattern: /^\/pet\/findByStatus$/,
                status: 202,
                create: () => [{ id: 2, name: 'Scenario pet' }],
            }),
        }))

        const { getMockResponse } = await import('./mock-client')
        const response = await getMockResponse(
            {
                method: 'GET',
                url: '/pet/findByStatus',
            },
            'default',
        )

        await expect(response.json()).resolves.toStrictEqual([{ id: 2, name: 'Scenario pet' }])
        expect(response.status).toBe(202)
        expect(response.statusText).toBe('Accepted')
    })

    it('возвращает нативный пустой Response для маршрута со статусом 204', async () => {
        const mockRoutes = [
            {
                method: 'DELETE',
                operationId: 'deletePet',
                pattern: /^\/pets\/[^/]+$/,
                status: 204,
                tag: 'pets',
            },
        ] satisfies MockRoute[]

        vi.doMock('./codegen/mock-client-routes', () => ({ mockRoutes }))

        const { getMockResponse } = await import('./mock-client')
        const response = await getMockResponse({
            method: 'DELETE',
            url: 'https://api.example.test/pets/pet_123?audit=true',
        })

        expect(response.status).toBe(204)
        expect(response.body).toBeNull()
        await expect(response.text()).resolves.toBe('')
        expect(response.headers.get('content-type')).toBeNull()
        expect(response.headers.get('x-mock-mode')).toBe('true')
    })
})

it.each(['admin', 'organizer'])('выдаёт CSV %s с именем файла и точным размером', async (scope) => {
    const { getMockResponse } = await import('./mock-client')
    const response = await getMockResponse({ url: `/api/v1/${scope}/events/1/participants/export` })
    const csv = await response.blob()
    expect(response.headers.get('content-type')).toBe('text/csv; charset=UTF-8')
    expect(response.headers.get('content-length')).toBe(String(csv.size))
    expect(response.headers.get('content-disposition')).toMatch(
        /^attachment; filename="participants-[0-9a-f-]{36}\.csv"$/,
    )
    await expect(csv.text()).resolves.toBe('e-mail;имя;дата записи;статус записи\r\n')
})
