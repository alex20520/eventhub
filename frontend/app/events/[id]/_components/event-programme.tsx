/* oxlint-disable react/no-array-index-key -- Plain-text entries have no IDs; this server-rendered list has no local state. */

interface ProgrammeEntry {
    description: string[]
    time: string
    title: string
}

function programmeEntries(programme: string) {
    const introduction: string[] = []
    const entries: ProgrammeEntry[] = []

    for (const line of programme.split(/\r?\n/)) {
        const value = line.trim()
        const match = /^((?:[01]\d|2[0-3]):[0-5]\d)[ \t\u2013\u2014-]/.exec(value)
        const time = match?.[1]
        const title =
            time === undefined
                ? undefined
                : value
                      .slice(time.length)
                      .trimStart()
                      .replace(/^[\u2013\u2014-]/, '')
                      .trimStart()

        if (time !== undefined && title !== undefined && title !== '') {
            entries.push({ time, title, description: [] })
        } else {
            const previous = entries.at(-1)

            if (previous === undefined) {
                introduction.push(line)
            } else {
                previous.description.push(line)
            }
        }
    }

    return { introduction: introduction.join('\n').trim(), entries }
}

export function EventProgramme({ programme }: { programme: string }) {
    const { entries, introduction } = programmeEntries(programme)

    if (entries.length === 0) {
        return (
            <div className="border-t border-input font-sans text-foreground">
                <p className={`
                    border-b border-border py-4.5 wrap-anywhere whitespace-pre-wrap
                    text-muted-foreground
                `}>{programme}</p>
            </div>
        )
    }

    return (
        <div className="border-t border-input font-sans text-foreground">
            {introduction !== '' ? <p className={`
                border-b border-border py-4.5 wrap-anywhere whitespace-pre-wrap
                text-muted-foreground
            `}>{introduction}</p> : null}
            <ol>
                {entries.map(({ description, time, title }, index) => (
                    <li key={`${time}:${index}`} className={`
                        grid grid-cols-[64px_minmax(0,1fr)] gap-3 border-b border-border py-4.5
                        md:grid-cols-[88px_minmax(0,1fr)] md:gap-5
                    `}>
                        <time className={`
                            pt-0.5 font-mono text-sm leading-[1.6] font-bold text-primary-hover
                        `} dateTime={time}>
                            {time}
                        </time>
                        <div className="min-w-0 wrap-anywhere">
                            <strong className="mb-1 block text-base leading-[1.6] font-bold">
                                {title}
                            </strong>
                            {description.join('\n').trim() !== '' ? <p className={`
                                text-sm leading-[1.6] font-normal whitespace-pre-wrap
                                text-muted-foreground
                            `}>{description.join('\n').trim()}</p> : null}
                        </div>
                    </li>
                ))}
            </ol>
        </div>
    )
}
