import { defineConfig, devices } from '@playwright/test'

const frontPort = process.env.REGISTRATION_FRONT_PORT ?? '3300'
const baseURL = process.env.REAL_REGISTRATION_BASE_URL ?? `http://127.0.0.1:${frontPort}`
const storageState =
    process.env.REAL_REGISTRATION_USE_STORAGE_STATE === 'true'
        ? process.env.REAL_REGISTRATION_STORAGE_STATE
        : undefined

export default defineConfig({
    expect: { timeout: 15_000 },
    forbidOnly: true,
    fullyParallel: false,
    reporter: [['line'], ['./src/tests/registration-real/sanitized-reporter.ts']],
    testDir: './src/tests/e2e',
    testMatch:
        /(registration-real\.(auth|create|mail)|registration-checkout-accessibility|cabinet-representative|cabinet-production|cabinet-participant)\.spec\.ts/,
    timeout: 60_000,
    use: {
        ...devices['Desktop Chrome'],
        baseURL,
        screenshot: 'off',
        trace: 'off',
        video: 'off',
        ...(storageState === undefined ? {} : { storageState }),
    },
    workers: 1,
})
