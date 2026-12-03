import { spawnSync } from 'node:child_process'

import { e2eBackendUrl } from './e2e-backend-url.mjs'

const npmCommand = process.platform === 'win32' ? 'npm.cmd' : 'npm'
const environment = {
    ...process.env,
    BACK_INTERNAL_URL: e2eBackendUrl(),
    NEXT_PUBLIC_FRONT_URL: `http://localhost:${process.env.FRONT_PORT ?? '3000'}`,
}

function runNpmScript(script, scriptEnvironment = environment, args = []) {
    const result = spawnSync(npmCommand, ['run', script, ...args], {
        env: scriptEnvironment,
        stdio: 'inherit',
    })

    if (result.error) {
        throw result.error
    }

    return result.status ?? 1
}

process.exitCode = runNpmScript('build')

if (process.exitCode === 0) {
    process.exitCode = runNpmScript(
        'test:e2e',
        {
            ...environment,
            PLAYWRIGHT_SERVER_MODE: 'standalone',
        },
        ['--', ...process.argv.slice(2)],
    )
}
