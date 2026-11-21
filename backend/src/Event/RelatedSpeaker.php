<?php

declare(strict_types=1);

namespace App\Event;

/** A speaker attached to one event with its per-event position. */
final readonly class RelatedSpeaker
{
    public function __construct(
        public int $position,
        public SpeakerContent $speaker,
    ) {
    }
}
