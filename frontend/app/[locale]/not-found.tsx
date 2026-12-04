import { NotFoundScreen } from '#/components/eventhub/not-found-screen'
import { getLocale } from '#/i18n/locale'

export default async function NotFound() {
    return <NotFoundScreen locale={await getLocale()} />
}
