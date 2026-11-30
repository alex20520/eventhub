<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * A stored notification the application step refuses to act on.
 *
 * Every reason is a stable code, so the inbox keeps a bounded diagnostic and the
 * worker output stays actionable without repeating stored bytes. Nothing is
 * committed when one of these is raised: the accepted row stays in the inbox and
 * the transition is reported as failed instead of half applied.
 */
final class PaymentApplicationRejected extends \RuntimeException
{
    /** The stored bytes are not a valid notification document. */
    public const string INVALID_DOCUMENT = 'invalid_stored_document';

    /** The stored event type and the signed body disagree. */
    public const string STORED_EVENT_MISMATCH = 'stored_event_mismatch';

    /** No local attempt can be resolved for the notification. */
    public const string ATTEMPT_NOT_FOUND = 'attempt_not_found';

    /** The signed metadata, ids or money contradict the locked attempt. */
    public const string ATTEMPT_MISMATCH = 'attempt_fact_mismatch';

    /** The stored seat snapshot no longer adds up to the attempt amount. */
    public const string SEAT_SNAPSHOT_MISMATCH = 'seat_snapshot_mismatch';

    /** The event or the group of the attempt disappeared. */
    public const string GROUP_NOT_FOUND = 'group_not_found';

    /** The representative of the group has no address for the summary letter. */
    public const string REPRESENTATIVE_UNKNOWN = 'representative_unknown';

    /** У отменённого места нет снимка отмены: решать возврат не по чему. */
    public const string CANCELLATION_SNAPSHOT_MISSING = 'cancellation_snapshot_missing';

    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function invalidDocument(): self
    {
        return new self(self::INVALID_DOCUMENT, 'The stored notification is not a valid gateway document.');
    }

    public static function storedEventMismatch(): self
    {
        return new self(self::STORED_EVENT_MISMATCH, 'The stored event type contradicts the signed body.');
    }

    public static function attemptNotFound(): self
    {
        return new self(self::ATTEMPT_NOT_FOUND, 'The notification points to no local payment attempt.');
    }

    public static function attemptMismatch(string $detail): self
    {
        return new self(self::ATTEMPT_MISMATCH, 'The notification contradicts the stored attempt: '.$detail.'.');
    }

    public static function seatSnapshotMismatch(): self
    {
        return new self(self::SEAT_SNAPSHOT_MISMATCH, 'The stored seat snapshot does not match the attempt amount.');
    }

    public static function groupNotFound(): self
    {
        return new self(self::GROUP_NOT_FOUND, 'The group or event of the payment attempt does not exist.');
    }

    public static function representativeUnknown(): self
    {
        return new self(self::REPRESENTATIVE_UNKNOWN, 'The representative of the group has no stored address.');
    }

    public static function cancellationSnapshotMissing(string $registrationId): self
    {
        return new self(self::CANCELLATION_SNAPSHOT_MISSING, 'The cancelled seat '.$registrationId.' has no stored cancellation snapshot.');
    }
}
