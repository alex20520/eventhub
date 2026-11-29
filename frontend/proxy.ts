import { chainProxy } from '#/proxy/chain'
import { injectHeaders } from '#/proxy/inject-headers'
import { localeRouting } from '#/proxy/locale-routing'
import { requestLogging } from '#/proxy/request-logging'

export const proxy = chainProxy([requestLogging, injectHeaders, localeRouting])

export const config = {
    matcher: [
        '/((?!api(?:/|$)|_next(?:/|$)|favicon.ico$|sitemap.xml$|robots.txt$|manifest.webmanifest$|images(?:/|$)).*)',
    ],
}
