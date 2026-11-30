<?php

declare(strict_types=1);

namespace App\Payment;

use App\Identity\Participant;
use App\Payment\DTO\Output\GroupPaymentStatusOutputDTO;
use App\Payment\Repository\PaymentStatusRepository;

/**
 * Reads the payment status of one registration group for its author.
 *
 * The answer is a pure read of stored facts: it creates or recovers no attempt,
 * makes no gateway call, inserts no idempotency key, confirms or expires no
 * seat, extends no hold and takes no lock. A pending hold whose original
 * deadline has passed is reported as effectively expired at the database read
 * instant even when the expiry worker has not run; the stored seat row keeps its
 * state.
 *
 * Foreign, unknown and syntactically invalid groups are indistinguishable: all
 * three answer the same 404. Administrative and organizer roles add no payment
 * right, so they do not widen this read.
 *
 * Applying signed results, confirming seats, background recovery, offers of a
 * new composition version and refunds are separate tasks.
 */
final readonly class GetGroupPaymentStatus
{
    private const string UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(private PaymentStatusRepository $payments)
    {
    }

    public function read(Participant $user, string $groupId): GroupPaymentStatusOutputDTO
    {
        // PostgreSQL expects a uuid, so a text id of another shape would fail
        // with a cast error instead of the same 404 as a foreign group.
        if (1 !== preg_match(self::UUID, $groupId)) {
            throw PaymentRejected::notFound();
        }
        $rows = $this->payments->groupStatus($groupId);
        $first = $rows[0] ?? null;
        if (null === $first || !hash_equals((string) $first['created_by'], $user->id)) {
            throw PaymentRejected::notFound();
        }

        return GroupPaymentStatusOutputDTO::fromRows($rows);
    }
}
