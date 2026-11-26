import { fileURLToPath } from 'node:url'

import { loadConfigFromFile } from 'vite'
import { defineConfig } from 'vitest/config'

export default defineConfig(async (environment) => {
    const configPath = fileURLToPath(new URL('../../vitest.config.ts', import.meta.url))
    const sharedConfig = await loadConfigFromFile(environment, configPath)

    if (!sharedConfig) {
        throw new Error('Unable to load the shared frontend Vitest configuration.')
    }

    return sharedConfig.config
})
