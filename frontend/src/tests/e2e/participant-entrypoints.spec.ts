import { expect, test } from '@playwright/test'

// eslint-disable-next-line vitest/prefer-each -- Playwright не предоставляет test.each.
for (const entrypoint of ['main', 'catalog']) {
    test(`сохраняет ingress и Origin через ${entrypoint}`, async ({ baseURL, request }) => {
        const origin = entrypoint === 'catalog' ? 'http://localhost:3101' : baseURL!
        const response = await request.get(`${origin}/en/auth`)
        expect(response.status()).toBe(200)
        expect(await response.text()).toContain('EventHub')

        for (const foreignOrigin of [undefined, 'null', 'https://attacker.example.test']) {
            const denied = await request.delete(`${origin}/api/participant/session`, {
                headers: foreignOrigin === undefined ? {} : { Origin: foreignOrigin },
            })
            expect(denied.status()).toBe(403)
            expect(await denied.json()).toEqual({ error: { code: 'invalid_origin' } })
        }

        const allowed = await request.delete(`${origin}/api/participant/session`, {
            headers: {
                Origin: origin,
                'X-EventHub-Ingress-Secret': 'client-forgery',
                'X-EventHub-Client-IP': '198.51.100.42',
            },
        })
        expect(allowed.status()).toBe(204)
        expect(allowed.headers()['cache-control']).toBe('no-store')
    })
}
