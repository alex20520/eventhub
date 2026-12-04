import type { ManagementPageProps } from '../_components/management-events-page'

import { ManagementEventsPage } from '../_components/management-events-page'

export const metadata = { robots: { index: false, follow: false } }
export const instant = false

export default function Page(props: ManagementPageProps) {
    return <ManagementEventsPage {...props} scope="organizer" />
}
