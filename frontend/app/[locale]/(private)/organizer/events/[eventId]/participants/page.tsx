import type { ParticipantsProps } from '../../../../_components/management-participants-page'

import { ManagementParticipantsPage } from '../../../../_components/management-participants-page'

export const metadata = { robots: { index: false, follow: false } }
export const instant = false

export default function Page(props: ParticipantsProps) {
    return <ManagementParticipantsPage {...props} scope="organizer" />
}
