import { adapterOas } from '@kubb/adapter-oas'
import { pluginClient } from '@kubb/plugin-client'
import { pluginFaker } from '@kubb/plugin-faker'
import { pluginTs } from '@kubb/plugin-ts'
import { pluginZod } from '@kubb/plugin-zod'
import { pascalCase } from 'change-case'
import { defineConfig } from 'kubb/config'

// Must stay in lockstep with backend RegistrationParticipantInputDTO::EMAIL_PATTERN.
// ASCII-only, no domain literals; dot-atom (≤64) or a non-empty quoted local part without
// whitespace; dotted domain labels (≤63) with a letter-starting TLD. Applied to the value
// trimmed with PHP's bounded trim character list (space, tab, LF, CR, NUL, vertical tab).
const PARTICIPANT_EMAIL_POLICY =
    "^(?:(?!.{65,}@)[A-Za-z0-9!#$%&'*+/=?^_`{|}~-]+(?:[.][A-Za-z0-9!#$%&'*+/=?^_`{|}~-]+)*|\"[A-Za-z0-9!#$%&'*+/=?^_`{|}~@.-]{1,64}\")@(?!.*[^.]{64,})[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:[.][A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)*[.][A-Za-z](?:[A-Za-z0-9-]*[A-Za-z0-9])?$"

export default defineConfig({
    plugins: [
        pluginTs({
            enum: { constCasing: 'pascalCase', type: 'asConst', typeSuffix: '' },
            output: { barrel: { type: 'named' }, path: 'types' },
            printer: { nodes: { blob: () => 'ReadableStream<Uint8Array>' } },
        }),
        pluginZod({
            output: { barrel: { type: 'named' }, path: 'schemas' },
            printer: {
                nodes: {
                    blob: () => 'z.instanceof(ReadableStream<Uint8Array>)',
                    email(node) {
                        if (node.name !== 'RegistrationParticipantRequestEmail') {
                            return this.base(node)
                        }

                        // Kubb's email node drops the OpenAPI pattern.
                        const length = node.max === undefined ? '' : `.max(${node.max})`
                        return `z.string()${length}.regex(/^[^\\x00]*$/).refine((value) => new RegExp(${JSON.stringify(PARTICIPANT_EMAIL_POLICY)}, 'i').test(value.replace(/^[ \\t\\n\\r\\0\\v]+|[ \\t\\n\\r\\0\\v]+$/g, '')))`
                    },
                    object(node) {
                        // A default does not make a required OpenAPI property optional.
                        // Only change Zod printing; retain metadata for types and Faker.
                        // Не подставляем маркер снятия в опубликованный ответ, где status отсутствует.
                        return this.base({
                            ...node,
                            properties: node.properties.map((property) =>
                                property.required ||
                                (node.name === 'EventResponse' && property.name === 'status')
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
                    blob: () => 'new Blob([faker.string.alpha()]).stream()',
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
