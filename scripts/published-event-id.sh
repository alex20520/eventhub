#!/usr/bin/env bash
# Source from the repository root; pass the Compose command as arguments.
published_event_id() {
    local event_id
    event_id=$("$@" exec -T postgres psql -X -U eventhub -d eventhub -Atq \
        -v ON_ERROR_STOP=1 \
        -c 'SELECT source_id FROM event_content WHERE published = true ORDER BY source_id LIMIT 1;') || return
    if [[ ! "$event_id" =~ ^[0-9]+$ ]]; then
        echo 'No published event found. Run make bootstrap or publish an event in Bitrix and run make sync.' >&2
        return 1
    fi
    printf '%s\n' "$event_id"
}
