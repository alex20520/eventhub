import { chainProxy } from '#/proxy/chain'
import { injectHeaders } from '#/proxy/inject-headers'
import { localeRouting } from '#/proxy/locale-routing'
import { participantIngress } from '#/proxy/participant-ingress'
import { requestLogging } from '#/proxy/request-logging'

export const proxy = chainProxy([participantIngress, requestLogging, injectHeaders, localeRouting])

export const config = {
    matcher: [
        '/((?!api/(?:health|ready|metrics)$|_next(?:/|$)|favicon.ico$|sitemap.xml$|robots.txt$|manifest.webmanifest$|images(?:/|$)).*)',
    ],
}
