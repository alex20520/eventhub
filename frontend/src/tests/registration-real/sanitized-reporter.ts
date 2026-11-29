import type { FullResult, Reporter, TestCase, TestResult } from '@playwright/test/reporter'

import { mkdirSync, writeFileSync } from 'node:fs'
import path from 'node:path'

/** Excludes browser state, errors, attachments, stdout, and config. */
export default class SanitizedRegistrationReporter implements Reporter {
    private readonly tests: { durationMs: number; status: string; title: string }[] = []

    onTestEnd(test: TestCase, result: TestResult) {
        this.tests.push({
            durationMs: result.duration,
            status: result.status,
            title: test.title,
        })
    }

    onEnd(result: FullResult) {
        const reportPath =
            process.env.REAL_REGISTRATION_REPORT ?? 'test-results/registration-real-playwright.json'
        mkdirSync(path.dirname(reportPath), { recursive: true })
        writeFileSync(
            reportPath,
            `${JSON.stringify({ status: result.status, tests: this.tests }, null, 2)}\n`,
            { mode: 0o600 },
        )
    }
}
