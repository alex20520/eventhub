import { readFileSync } from 'node:fs'
import { parseEnv } from 'node:util'

export function e2eBackendUrl() {
    if (process.env.BACK_INTERNAL_URL) return process.env.BACK_INTERNAL_URL

    let port = process.env.APP_PORT
    if (!port) {
        try {
            port = parseEnv(readFileSync(new URL('../../.env', import.meta.url), 'utf8')).APP_PORT
        } catch (error) {
            if (error.code !== 'ENOENT') throw error
        }
    }

    return `http://api.eventhub.127.0.0.1.nip.io:${port || '8080'}`
}
