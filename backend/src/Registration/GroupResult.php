<?php

declare(strict_types=1);

namespace App\Registration;

final readonly class GroupResult
{
    /** @param list<SeatResult> $seats */
    public function __construct(
        public string $groupId,
        public string $eventId,
        public array $seats,
        public int $amountMinor,
        public ?string $currency,
        public ?\DateTimeImmutable $holdExpiresAt,
        public bool $replayed = false,
    ) {
    }

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        return [
            'groupId' => $this->groupId,
            'eventId' => $this->eventId,
            'seats' => array_map(static fn (SeatResult $seat): array => [
                'registrationId' => $seat->registrationId,
                'participantName' => $seat->participantName,
                'status' => $seat->status->value,
                'amountMinor' => $seat->amountMinor,
                'currency' => $seat->currency,
            ], $this->seats),
            'amountMinor' => $this->amountMinor,
            'currency' => $this->currency,
            'holdExpiresAt' => $this->holdExpiresAt?->format(\DateTimeInterface::RFC3339),
        ];
    }

    /** @param array<string, mixed> $snapshot */
    public static function replay(array $snapshot): self
    {
        return new self(
            $snapshot['groupId'],
            $snapshot['eventId'],
            array_map(static fn (array $seat): SeatResult => new SeatResult(
                $seat['registrationId'], $seat['participantName'], RegistrationStatus::from($seat['status']), $seat['amountMinor'], $seat['currency'],
            ), $snapshot['seats']),
            $snapshot['amountMinor'],
            $snapshot['currency'],
            null === $snapshot['holdExpiresAt'] ? null : new \DateTimeImmutable($snapshot['holdExpiresAt']),
            replayed: true,
        );
    }
}
