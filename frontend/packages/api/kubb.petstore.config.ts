import { defineConfig } from 'kubb/config'

import baseConfig from './kubb.config'

/** Petstore is generator coverage only; it is intentionally absent from @repo/api exports. */
export default defineConfig({
    ...baseConfig,
    input: './var/petstore.yaml',
    output: { ...baseConfig.output, path: './petstore-codegen' },
})
