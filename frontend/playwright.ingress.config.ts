import { defineConfig } from '@playwright/test'

export default defineConfig({
    fullyParallel: false,
    reporter: 'list',
    retries: 0,
    testDir: './src/tests/e2e',
    testMatch: [
        'participant-ingress.spec.ts',
        'management-export.spec.ts',
        'employee-preview.spec.ts',
        'organizer-workspace.spec.ts',
        'admin-workspace.spec.ts',
    ],
    timeout: 60_000,
    use: { baseURL: process.env.INGRESS_TEST_URL },
    workers: 1,
})
