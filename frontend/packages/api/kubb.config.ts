import { adapterOas } from '@kubb/adapter-oas'
import { pluginClient } from '@kubb/plugin-client'
import { pluginFaker } from '@kubb/plugin-faker'
import { pluginTs } from '@kubb/plugin-ts'
import { pluginZod } from '@kubb/plugin-zod'
import { pascalCase } from 'change-case'
import { defineConfig } from 'kubb/config'

export default defineConfig({
    plugins: [
        pluginTs({
            enum: { constCasing: 'pascalCase', type: 'asConst', typeSuffix: '' },
            output: { barrel: { type: 'named' }, path: 'types' },
        }),
        pluginZod({
            output: { barrel: { type: 'named' }, path: 'schemas' },
            printer: {
                nodes: {
                    email(node) {
                        if (node.name !== 'RegistrationParticipantRequestEmail') {
                            return this.base(node)
                        }

                        const length = node.max === undefined ? '' : `.max(${node.max})`
                        return `z.string()${length}.refine((value) => z.email({ pattern: z.regexes.rfc5322Email }).safeParse(value.trim()).success)`
                    },
                    object(node) {
                        // A default does not make a required OpenAPI property optional.
                        // Only change Zod printing; retain metadata for types and Faker.
                        return this.base({
                            ...node,
                            properties: node.properties.map((property) =>
                                property.required
                                    ? {
                                          ...property,
                                          schema: { ...property.schema, default: undefined },
                                      }
                                    : property,
                            ),
                        })
                    },
                },
            },
        }),
        pluginClient({
            importPath: '../../client',
            output: { barrel: { type: 'named' }, path: 'clients' },
            throwOnErrorDefault: false,
            validator: { response: 'zod' },
        }),
        pluginFaker({
            output: { barrel: { type: 'named' }, path: 'faker' },
            printer: {
                nodes: {
                    string(node) {
                        if (/^Event(?:CatalogItem|View)AmountMinor/.test(node.name ?? '')) {
                            return 'faker.number.bigInt({ min: 9007199254740992n, max: 9223372036854775807n }).toString()'
                        }
                        return this.base(node)
                    },
                },
            },
            resolver: {
                name: (name) => `fake${pascalCase(name, { mergeAmbiguousCharacters: true })}`,
            },
            typeMode: 'schema',
        }),
    ],
    // Redocly validates the canonical 3.2 contract before this adapter runs.
    // Kubb's validator accepts only 2.0/3.0/3.1; parity checks cover our 3.2 subset.
    adapter: adapterOas({
        dateType: 'stringOffset',
        emptySchemaType: 'unknown',
        integerType: 'number',
        unknownType: 'unknown',
        validate: false,
    }),
    input: './bundled.yaml',
    output: { barrel: false, clean: true, path: './codegen' },
})
