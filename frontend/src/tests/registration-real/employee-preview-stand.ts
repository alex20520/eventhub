import { execFileSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { mkdtempSync, readFileSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import path from 'node:path'

const flag = 'EMPLOYEE_OCCUPANCY_SUMMARY_ENABLED'

export function docker(...args: string[]) {
    try {
        return execFileSync('docker', args, {
            encoding: 'utf8',
            stdio: ['pipe', 'pipe', 'pipe'],
            timeout: 60_000,
        }).trim()
    } catch {
        throw new Error(
            `Команда Docker ${args[0] ?? ''} не выполнена; проверьте стенд без публикации окружения`,
        )
    }
}

interface Container {
    Config: { Env: string[]; Hostname: string; Labels: Record<string, string> }
    HostConfig: Record<string, unknown>
    Mounts: unknown[]
    State: { Health: { Status: string } }
}

function stableConfig({
    Env: _env,
    Hostname: _hostname,
    Labels: _labels,
    ...config
}: Container['Config']) {
    return config
}

export function previewStand(api: string) {
    const inspect = () => (JSON.parse(docker('inspect', api)) as Container[])[0]!
    const original = inspect()
    const labels = original.Config.Labels
    const root = labels['com.docker.compose.project.working_dir']!
    const files = labels['com.docker.compose.project.config_files']!.split(',')
    const compose = [
        'compose',
        '-p',
        labels['com.docker.compose.project']!,
        ...files.flatMap((f) => ['-f', f]),
    ]
    const privateDir = mkdtempSync(path.resolve(tmpdir(), 'eventhub-preview-ui-'))
    const baseline = [...original.Config.Env].sort()
    const sources = ['.env', 'backend/.env', 'frontend/.env', ...files].map((file) =>
        path.resolve(root, file),
    )
    const hashes = () =>
        sources.map((file) => createHash('sha256').update(readFileSync(file)).digest('hex'))
    const beforeHashes = hashes()
    writeFileSync(path.resolve(privateDir, 'api.before.json'), JSON.stringify(original), {
        mode: 0o600,
    })

    function apply(value?: boolean) {
        const environment =
            value === undefined
                ? baseline
                : [
                      ...baseline.filter((entry) => !entry.startsWith(`${flag}=`)),
                      `${flag}=${String(value)}`,
                  ].sort()
        const override = path.resolve(privateDir, 'apply.yaml')
        writeFileSync(
            override,
            `services:\n  api:\n    environment: !override ${JSON.stringify(environment).replaceAll('$', '$$')}\n`,
            { mode: 0o600 },
        )
        docker(
            ...compose,
            '-f',
            override,
            'run',
            '--rm',
            '--no-deps',
            'api',
            'php',
            'bin/console',
            'cache:clear',
        )
        docker(
            ...compose,
            '-f',
            override,
            'up',
            '-d',
            '--no-deps',
            '--force-recreate',
            '--wait',
            'api',
        )
        const current = inspect()

        if (JSON.stringify([...current.Config.Env].sort()) !== JSON.stringify(environment)) {
            throw new Error('Окружение API отличается от выбранной конфигурации')
        }

        if (current.State.Health.Status !== 'healthy') {
            throw new Error('API не готов после применения настройки')
        }
    }

    return {
        originalFlag:
            baseline.find((entry) => entry.startsWith(`${flag}=`))?.split('=')[1] ??
            'absent (default false)',
        apply,
        restore() {
            apply()
            const current = inspect()
            const unchanged =
                JSON.stringify(stableConfig(current.Config)) ===
                    JSON.stringify(stableConfig(original.Config)) &&
                JSON.stringify(current.Mounts) === JSON.stringify(original.Mounts) &&
                JSON.stringify(current.HostConfig) === JSON.stringify(original.HostConfig) &&
                JSON.stringify(hashes()) === JSON.stringify(beforeHashes)

            if (!unchanged) {
                throw new Error(
                    `Конфигурация изменилась; приватный снимок оставлен в ${privateDir}`,
                )
            }

            // Compose хранит путь override в labels; файл нужен и после восстановления стенда.
            return { environmentRestored: true, sourceFilesUnchanged: true, apiHealthy: true }
        },
    }
}
