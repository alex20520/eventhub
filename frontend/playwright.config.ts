import { defineConfig, devices } from '@playwright/test'

const port = process.env.FRONT_PORT ?? '3000'

const baseURL = `http://localhost:${port}`
const catalogBaseURL = 'http://localhost:3101'

process.env.ENVIRONMENT_URL = baseURL

const CI = process.env.CI === 'true'
const serverMode = process.env.PLAYWRIGHT_SERVER_MODE ?? (CI ? 'standalone' : 'development')

if (serverMode !== 'development' && serverMode !== 'standalone') {
    throw new Error(`Unsupported PLAYWRIGHT_SERVER_MODE: ${serverMode}`)
}

const usesStandaloneServer = serverMode === 'standalone'

/** See https://playwright.dev/docs/test-configuration. */
export default defineConfig({
    forbidOnly: CI,
    fullyParallel: true,
    projects: [
        {
            name: 'chromium',
            testIgnore: [
                '**/catalog.spec.ts',
                '**/event-booking.spec.ts',
                '**/routing.spec.ts',
                '**/registration-real.*.spec.ts',
            ],
            use: { ...devices['Desktop Chrome'] },
        },
        {
            name: 'catalog',
            testMatch: ['**/catalog.spec.ts', '**/routing.spec.ts', '**/event-booking.spec.ts'],
            use: { ...devices['Desktop Chrome'], baseURL: catalogBaseURL },
        },
    ],
    reporter: 'html',
    retries: CI ? 2 : 0,
    testDir: './src/tests/e2e',
    timeout: 30 * 1000,
    use: {
        baseURL,
        trace: 'on-first-retry',
    },
    webServer: [
        {
            command: usesStandaloneServer ? 'npm run prod' : 'npm run dev',
            env: { HOSTNAME: '127.0.0.1', PORT: port },
            reuseExistingServer: !usesStandaloneServer,
            timeout: 2 * 60 * 1000,
            url: baseURL,
        },
        {
            command: 'node src/tests/fixtures/catalog/server.mjs',
            reuseExistingServer: false,
            url: 'http://127.0.0.1:4101/health',
        },
        {
            command: 'npx next dev --webpack',
            env: {
                BACK_INTERNAL_URL: 'http://127.0.0.1:4101',
                HOSTNAME: '127.0.0.1',
                NEXT_DIST_DIR: '.next/catalog',
                NEXT_PUBLIC_FRONT_URL: catalogBaseURL,
                PORT: '3101',
            },
            reuseExistingServer: false,
            timeout: 120_000,
            url: catalogBaseURL,
        },
    ],
    workers: 4,
})
