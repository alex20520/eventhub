import { createServer } from 'node:http'

const calls = []

createServer(async (request, response) => {
    if (request.url === '/calls') {
        response.setHeader('content-type', 'application/json')
        response.end(JSON.stringify(calls))
        return
    }

    let body = ''

    for await (const chunk of request) {
        body += chunk
    }

    calls.push({ path: request.url, headers: request.headers, body })

    response.statusCode = request.url === '/api/v1/auth/email-codes' ? 202 : 404
    response.end()
}).listen(8000, '0.0.0.0')
