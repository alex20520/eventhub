import { spawn, spawnSync } from 'node:child_process'
import { randomBytes } from 'node:crypto'
import { createServer, request } from 'node:http'

import { e2eBackendUrl } from './e2e-backend-url.mjs'
import { ingressHeaders } from './test-ingress-headers.mjs'

const mode = process.argv[2]

if (!['catalog', 'development', 'standalone'].includes(mode)) {
    throw new Error('Expected development, standalone or catalog')
}

const publicPort = mode === 'catalog' ? '3101' : (process.env.FRONT_PORT ?? '3000')
const secret = randomBytes(32).toString('hex')
const environment = {
    ...process.env,
    BACK_INTERNAL_URL: mode === 'catalog' ? 'http://127.0.0.1:4101' : e2eBackendUrl(),
    EVENTHUB_INGRESS_SECRET: secret,
    NEXT_PUBLIC_FRONT_URL: `http://localhost:${publicPort}`,
}
let server
let proxy
let stopping = false
const upgradedSockets = new Set()

function stop(status) {
    if (stopping) {
        return
    }

    stopping = true
    proxy?.close()
    proxy?.closeAllConnections()

    for (const socket of upgradedSockets) {
        socket.destroy()
    }

    server?.kill('SIGTERM')
    const deadline = setTimeout(() => server?.kill('SIGKILL'), 5000)
    deadline.unref()
    server?.once('exit', () => clearTimeout(deadline))
    process.exitCode = status
}

process.once('SIGINT', () => stop(130))
process.once('SIGTERM', () => stop(0))

try {
    const reservation = createServer()
    await new Promise((resolve, reject) => {
        reservation.once('error', reject)
        reservation.listen(0, '127.0.0.1', resolve)
    })
    const internalPort = reservation.address().port
    await new Promise((resolve) => {
        reservation.close(resolve)
    })

    if (stopping) {
        // Процесс уже получил сигнал до запуска дочернего Next.
        // oxlint-disable-next-line unicorn/no-process-exit
        process.exit(process.exitCode ?? 0)
    }

    const standalone = mode === 'standalone'

    if (standalone) {
        const prepare = spawnSync(process.execPath, ['tools/prepare-standalone.mjs'], {
            stdio: 'inherit',
        })

        if (prepare.status !== 0) {
            throw new Error('Could not prepare standalone assets')
        }
    }

    server = spawn(
        process.execPath,
        standalone
            ? ['--env-file-if-exists=.env', '.next/standalone/server.js']
            : [
                  'node_modules/next/dist/bin/next',
                  'dev',
                  '--webpack',
                  '--hostname',
                  '127.0.0.1',
                  '--port',
                  String(internalPort),
              ],
        {
            env: {
                ...environment,
                HOSTNAME: '127.0.0.1',
                PORT: String(internalPort),
                ...(standalone
                    ? {}
                    : { NEXT_DIST_DIR: process.env.NEXT_DIST_DIR ?? `.next/e2e-${mode}` }),
            },
            stdio: 'inherit',
        },
    )
    server.once('error', () => {
        console.error('Could not start the test Next.js process')
        stop(1)
    })
    server.once('exit', (code) => stop(code ?? 1))

    // Это HTTP-фикстура для обычных E2E; поставляемый Nginx проверяется отдельно.
    proxy = createServer((incoming, outgoing) => {
        const upstream = request(
            {
                hostname: '127.0.0.1',
                port: internalPort,
                path: incoming.url,
                method: incoming.method,
                headers: ingressHeaders(incoming.headers, incoming.socket.remoteAddress, secret),
            },
            (response) => {
                response.once('error', () => outgoing.destroy())
                outgoing.writeHead(response.statusCode, response.headers)
                response.pipe(outgoing)
            },
        )
        upstream.once('error', () => {
            if (!outgoing.headersSent) {
                outgoing.writeHead(502)
            }

            outgoing.end()
        })
        incoming.once('aborted', () => upstream.destroy())
        outgoing.once('close', () => upstream.destroy())
        incoming.pipe(upstream)
    })
    proxy.on('upgrade', (incoming, socket, head) => {
        if (incoming.headers.upgrade?.toLowerCase() !== 'websocket') {
            socket.destroy()
            return
        }

        const upstream = request({
            hostname: '127.0.0.1',
            port: internalPort,
            path: incoming.url,
            method: incoming.method,
            headers: {
                ...ingressHeaders(incoming.headers, incoming.socket.remoteAddress, secret),
                connection: 'Upgrade',
                upgrade: 'websocket',
            },
        })
        upstream.once('upgrade', (response, target, targetHead) => {
            upgradedSockets.add(socket)
            upgradedSockets.add(target)
            let headers = ''

            for (let index = 0; index < response.rawHeaders.length; index += 2) {
                headers += `${response.rawHeaders[index]}: ${response.rawHeaders[index + 1]}\r\n`
            }

            socket.write(`HTTP/1.1 101 Switching Protocols\r\n${headers}\r\n`)

            if (head.length > 0) {
                target.write(head)
            }

            if (targetHead.length > 0) {
                socket.write(targetHead)
            }

            socket.once('close', () => {
                upgradedSockets.delete(socket)
                target.destroy()
            })
            target.once('close', () => {
                upgradedSockets.delete(target)
                socket.destroy()
            })
            target.once('error', () => socket.destroy())
            socket.pipe(target).pipe(socket)
        })
        upstream.once('response', () => {
            upstream.destroy()
            socket.destroy()
        })
        upstream.once('error', () => socket.destroy())
        socket.once('error', () => upstream.destroy())
        socket.once('close', () => upstream.destroy())
        upstream.end()
    })
    proxy.once('error', () => {
        console.error('Could not bind the test ingress loopback port')
        stop(1)
    })
    proxy.listen(Number(publicPort), '127.0.0.1')
} catch {
    console.error('Could not initialize the test ingress')
    stop(1)
}
