<?php

declare(strict_types=1);

namespace App\Payment;

use App\Identity\Participant;
use App\Payment\DTO\Output\GroupPaymentOutputDTO;
use App\Payment\Entity\Payment;
use App\Payment\Integration\Gateway\GatewayClient;
use App\Payment\Integration\Gateway\GatewayHttpRejection;
use App\Payment\Integration\Gateway\GatewayOutcomeUnknown;
use App\Payment\Integration\Gateway\GatewayPayment;
use App\Payment\Integration\Gateway\GatewayProtocolViolation;
use App\Payment\Repository\PaymentRepository;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationGroup;
use App\Registration\Entity\RegistrationRequestKey;
use App\Registration\Repository\SeatLedger;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Creates one payment attempt for the current composition of a group.
 *
 * The attempt row, the exact gateway POST bytes and the gateway idempotency key
 * are committed before any external call. The gateway is then called without a
 * database transaction and without the shared event row lock. Its result is
 * stored in a second short transaction that re-takes the same event lock and
 * rechecks the composition version, the offered attempt, the original hold
 * deadline and an already accounted success before a payable link is returned.
 *
 * После смены состава ссылка прежней версии не предлагается: первый проход
 * только снимает набор попыток, сверка идёт вне транзакции, а второй проход под
 * блокировкой заново проверяет версию, срок, набор попыток и известную оплату.
 * Снятие ссылки не заявляет отмену у шлюза и не стирает ключ, тело и внешние
 * факты попытки.
 *
 * Applying notifications, reading payment status, confirming seats and
 * background recovery are separate tasks and are not implemented here.
 */
final class CreateGroupPayment
{
    private const string OPERATION = 'createGroupPayment';
    private const string UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly PaymentRepository $payments,
        private readonly ReconcilePaymentAttempts $reconcile,
        private readonly GatewayClient $gateway,
        #[Autowire(env: 'PAYMENT_GATEWAY_RETURN_URL')]
        private readonly string $returnUrl,
        #[Autowire(env: 'PAYMENT_GATEWAY_NOTIFICATION_URL')]
        private readonly string $notificationUrl,
    ) {
    }

    public function create(Participant $user, string $groupId, int $paymentVersion, ?string $clientKey): GroupPaymentResult
    {
        $decision = $this->decide($user, $groupId, $paymentVersion, $clientKey, null);
        if (null !== $decision->attempt) {
            return $this->continueAttempt($decision->attempt);
        }
        if (null !== $decision->waitingAttemptId) {
            return $this->present($decision->waitingAttemptId, false);
        }

        // Сверка прежних попыток идёт вне транзакции и вне блокировки мероприятия.
        $waiting = $this->reconcileSuperseded($decision->unresolvedAttemptIds);
        if (null !== $waiting) {
            return $this->present($waiting, false);
        }
        $frontier = $decision->frontier;
        if (null === $frontier) {
            throw new \LogicException('The replacement decision carries no attempt frontier.');
        }
        $allocated = $this->decide($user, $groupId, $paymentVersion, $clientKey, $frontier);
        if (null !== $allocated->attempt) {
            return $this->continueAttempt($allocated->attempt);
        }
        if (null === $allocated->waitingAttemptId) {
            throw new \LogicException('The replacement decision neither created nor blocked an attempt.');
        }

        return $this->present($allocated->waitingAttemptId, false);
    }

    /**
     * Сверяет прежние незавершённые попытки группы со шлюзом.
     *
     * Возвращает попытку, которую нельзя заменять: исход не доказан, ответ
     * противоречит сохранённым фактам или оплата уже найдена. Только проверенные
     * `pending`/`succeeded` или окончательный отказ разрешают замену, причём
     * найденный успех отсекается отдельной проверкой перед выдачей.
     *
     * @param list<string> $paymentIds
     */
    private function reconcileSuperseded(array $paymentIds): ?string
    {
        foreach ($paymentIds as $paymentId) {
            if (!$this->reconcile->isResolved($this->reconcile->reconcileAttempt($paymentId))) {
                return $paymentId;
            }
        }

        return null;
    }

    /**
     * Один проход решения под общей блокировкой мероприятия.
     *
     * Без ожидаемого отпечатка попытка не создаётся: проход только проверяет
     * доступность оплаты и сообщает, какие попытки нужно сверить. С отпечатком
     * проход перепроверяет версию, исходный срок, состав, известный успех и
     * неизменность набора попыток, прежде чем сохранить единственную
     * предлагаемую попытку текущей версии. Ни один запрос к шлюзу здесь не
     * выполняется.
     */
    private function decide(
        Participant $user,
        string $groupId,
        int $paymentVersion,
        ?string $clientKey,
        ?string $expectedFrontier,
    ): PaymentOfferDecision {
        if (1 !== preg_match(self::UUID, $groupId)) {
            throw PaymentRejected::notFound();
        }
        $hash = hash('sha256', json_encode([$groupId, $paymentVersion], JSON_THROW_ON_ERROR));

        for ($cycle = 1; $cycle <= 2; ++$cycle) {
            $em = $this->manager();
            $connection = $em->getConnection();
            $ledger = new SeatLedger($connection, $em);
            $connection->beginTransaction();

            try {
                $group = $this->payments->group($groupId);
                if (null === $group || !hash_equals((string) $group['created_by'], $user->id)) {
                    // Foreign, unknown and malformed groups are indistinguishable to the caller.
                    throw PaymentRejected::notFound();
                }
                // The same event row lock as registration, cancellation and import.
                $event = $ledger->lockEvent((string) $group['event_id']);
                if (null === $event) {
                    throw PaymentRejected::notFound();
                }
                $now = $event->now;
                $group = $this->payments->group($groupId);
                if (null === $group || !hash_equals((string) $group['created_by'], $user->id)) {
                    throw PaymentRejected::notFound();
                }

                if (null !== $clientKey) {
                    $stored = $ledger->findReplayKey($user->id, self::OPERATION, $clientKey);
                    if (null !== $stored) {
                        if (!hash_equals($stored['request_hash'], $hash)) {
                            throw PaymentRejected::idempotencyConflict();
                        }
                        /** @var array<string, mixed> $snapshot */
                        $snapshot = json_decode($stored['response_snapshot'], true, 512, JSON_THROW_ON_ERROR);
                        $paymentId = $snapshot['paymentId'] ?? null;
                        if (!is_string($paymentId) || !$this->payments->attemptBelongsToGroup($paymentId, $groupId)) {
                            throw new \LogicException('The stored payment request key points to no attempt of its group.');
                        }
                        $connection->commit();

                        return PaymentOfferDecision::attempt(new PreparedPaymentAttempt($paymentId, false));
                    }
                }

                $currentVersion = (int) $group['payment_version'];
                if ($paymentVersion !== $currentVersion) {
                    throw PaymentRejected::versionConflict($paymentVersion, $currentVersion);
                }
                if ($this->payments->hasAccountedSuccess($groupId)) {
                    throw PaymentRejected::alreadyAccounted();
                }
                $knownSuccess = $this->payments->knownSuccessAttemptId($groupId);
                if (null !== $knownSuccess) {
                    // Известный успех уже оплаченной попытки не заменяется новой ссылкой.
                    $connection->commit();

                    return PaymentOfferDecision::waiting($knownSuccess);
                }
                $offered = $this->payments->offeredAttemptId($groupId, $currentVersion);
                if (null !== $offered) {
                    // Another request (possibly with a different client key) already
                    // stored the single offered attempt of this version. Link this
                    // operation to that attempt too, so its replay stays on the
                    // original attempt even after the composition changes.
                    if (null !== $clientKey) {
                        $ledger->save($this->requestKey($ledger, $user->id, $clientKey, $hash, $groupId, $offered, $currentVersion, $now));
                        $em->flush();
                    }
                    $connection->commit();

                    return PaymentOfferDecision::attempt(new PreparedPaymentAttempt($offered, false));
                }

                $facts = $this->payments->attemptFacts($groupId);
                $holdExpiresAt = null === $group['hold_expires_at'] ? null : new \DateTimeImmutable((string) $group['hold_expires_at']);
                if (null === $holdExpiresAt) {
                    throw PaymentRejected::notAvailable('free');
                }
                if ($holdExpiresAt <= $now) {
                    throw PaymentRejected::notAvailable('hold_expired');
                }
                $seats = $ledger->payableSeatsForGroup($groupId, $now);
                if ([] === $seats) {
                    throw PaymentRejected::notAvailable('no_pending_seats');
                }

                if (null === $expectedFrontier) {
                    $connection->commit();

                    return PaymentOfferDecision::replacement(self::unresolvedAttemptIds($facts), self::attemptFrontier($facts));
                }
                // После сверки `pending` — проверенный живой факт, а `created` и
                // `uncertain` по-прежнему не доказывают отсутствие оплаты. Другой
                // набор попыток означает, что сверка описывает уже не это состояние.
                $unknown = self::attemptIdsWith($facts, [PaymentStatus::Created->value, PaymentStatus::Uncertain->value]);
                if ([] !== $unknown || !hash_equals($expectedFrontier, self::attemptFrontier($facts))) {
                    $connection->commit();

                    return PaymentOfferDecision::waiting(self::visibleAttemptId($facts) ?? throw new \LogicException('No attempt explains the stale reconciliation.'));
                }

                $lines = [];
                $currency = null;
                $total = 0;
                foreach ($seats as $seat) {
                    $seatCurrency = $seat['currency'];
                    if (null === $seatCurrency || 1 !== preg_match('/\A[A-Z]{3}\z/', $seatCurrency)) {
                        throw new \LogicException('A payable seat has no valid currency snapshot.');
                    }
                    if (null === $currency) {
                        $currency = $seatCurrency;
                    } elseif ($currency !== $seatCurrency) {
                        throw new \LogicException('Payable seats of one group use different currencies.');
                    }
                    if ($seat['amount_minor'] < 0 || $total > PHP_INT_MAX - $seat['amount_minor']) {
                        throw PaymentRejected::invalidRequest('Сумма заявки превышает допустимый диапазон.');
                    }
                    $total += $seat['amount_minor'];
                    $lines[] = [
                        // The breakdown row needs its own global id; the seat id is
                        // only its association and repeats across attempts.
                        'id' => $ledger->newId(),
                        'registration' => $em->getReference(Registration::class, $seat['id']),
                        'amountMinor' => $seat['amount_minor'],
                    ];
                }
                if (null === $currency || 0 === $total) {
                    throw PaymentRejected::notAvailable('no_pending_seats');
                }

                $paymentId = $ledger->newId();
                $attemptNumber = $this->payments->nextAttemptNumber($groupId);
                $requestBody = $this->requestBody($paymentId, $groupId, $currentVersion, $total, $currency, $event->title);
                $payment = Payment::offer(
                    $paymentId,
                    $em->getReference(RegistrationGroup::class, $groupId),
                    $currentVersion,
                    $attemptNumber,
                    $holdExpiresAt,
                    $currency,
                    'eh-'.bin2hex(random_bytes(23)),
                    $requestBody,
                    $lines,
                    $now,
                );
                $em->persist($payment);
                if (null !== $clientKey) {
                    $ledger->save($this->requestKey($ledger, $user->id, $clientKey, $hash, $groupId, $paymentId, $currentVersion, $now));
                }
                $em->flush();
                $connection->commit();

                return PaymentOfferDecision::attempt(new PreparedPaymentAttempt($paymentId, true));
            } catch (\Throwable $error) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
                $this->registry->resetManager();
                // A concurrent request may have stored the same client key or the
                // single offered attempt of this version. Re-read it once.
                if ($error instanceof UniqueConstraintViolationException && $cycle < 2) {
                    continue;
                }

                throw $error;
            }
        }

        throw new \LogicException('Payment preparation did not settle.');
    }

    /** Продолжает сохранённую попытку: повторяет неизвестный POST и показывает сохранённые факты. */
    private function continueAttempt(PreparedPaymentAttempt $prepared): GroupPaymentResult
    {
        $attempt = $this->attempt($prepared->paymentId);

        if (in_array($attempt->getStatus(), [PaymentStatus::Created, PaymentStatus::Uncertain], true)) {
            try {
                $gatewayPayment = $this->gateway->create(
                    $attempt->getIdempotencyKey(),
                    $attempt->getRequestBody(),
                    $attempt->getAmountMinor(),
                    $attempt->getCurrency(),
                    [
                        'order_id' => $attempt->getGroup()->getId(),
                        'payment_attempt_id' => $attempt->getId(),
                        'payment_version' => (string) $attempt->getPaymentVersion(),
                    ],
                );
            } catch (GatewayOutcomeUnknown) {
                $this->markUnknown($prepared->paymentId, null);

                return $this->present($prepared->paymentId, $prepared->createdHere);
            } catch (GatewayHttpRejection $rejection) {
                // Ответ 4xx на отправку или повтор не доказывает, что прежний POST
                // не прошёл. Попытку, её ключ и тело сохраняем.
                $this->markUnknown($prepared->paymentId, 'gateway_http_rejection_'.$rejection->httpStatus.': '.$rejection->getMessage());

                return $this->present($prepared->paymentId, $prepared->createdHere);
            } catch (GatewayProtocolViolation $violation) {
                $this->markUnknown($prepared->paymentId, 'gateway_protocol_violation: '.$violation->getMessage());

                return $this->present($prepared->paymentId, $prepared->createdHere);
            }
            $this->storeGatewayPayment($prepared->paymentId, $gatewayPayment);
        }

        return $this->present($prepared->paymentId, $prepared->createdHere);
    }

    /**
     * Попытки, исход которых ещё не установлен: `created` (POST мог не уйти),
     * `uncertain` (ответ неизвестен) и `pending` (ссылка может быть оплачена).
     *
     * @param list<array{id: string, payment_version: int, status: string, gateway_payment_id: ?string}> $facts
     *
     * @return list<string>
     */
    private static function unresolvedAttemptIds(array $facts): array
    {
        return self::attemptIdsWith($facts, [PaymentStatus::Created->value, PaymentStatus::Uncertain->value, PaymentStatus::Pending->value]);
    }

    /**
     * @param list<array{id: string, payment_version: int, status: string, gateway_payment_id: ?string}> $facts
     * @param list<string>                                                                                     $statuses
     *
     * @return list<string>
     */
    private static function attemptIdsWith(array $facts, array $statuses): array
    {
        $ids = [];
        foreach ($facts as $attempt) {
            if (in_array($attempt['status'], $statuses, true)) {
                $ids[] = $attempt['id'];
            }
        }

        return $ids;
    }

    /**
     * Отпечаток набора попыток группы: идентификаторы и версии состава.
     *
     * Статусы и внешние ID не входят: их законно меняет собственная сверка, а
     * снятие ссылки не меняет денег. Появившаяся или исчезнувшая попытка делает
     * результат сверки устаревшим.
     *
     * @param list<array{id: string, payment_version: int, status: string, gateway_payment_id: ?string}> $facts
     */
    private static function attemptFrontier(array $facts): string
    {
        $frontier = array_map(static fn (array $fact): array => [$fact['id'], $fact['payment_version']], $facts);

        return hash('sha256', json_encode($frontier, JSON_THROW_ON_ERROR));
    }

    /**
     * Наиболее существенный сохранённый факт группы: успех, затем неразрешённая
     * попытка, иначе последняя. Тем же приоритетом отвечает чтение статуса.
     *
     * @param list<array{id: string, payment_version: int, status: string, gateway_payment_id: ?string}> $facts
     */
    private static function visibleAttemptId(array $facts): ?string
    {
        $selected = null;
        $rank = -1;
        foreach ($facts as $attempt) {
            $attemptRank = match ($attempt['status']) {
                PaymentStatus::Succeeded->value => 3,
                PaymentStatus::Created->value, PaymentStatus::Uncertain->value => 2,
                PaymentStatus::Pending->value => 1,
                default => 0,
            };
            if ($attemptRank >= $rank) {
                $selected = $attempt['id'];
                $rank = $attemptRank;
            }
        }

        return $selected;
    }

    private function requestKey(
        SeatLedger $ledger,
        string $ownerId,
        string $clientKey,
        string $hash,
        string $groupId,
        string $paymentId,
        int $paymentVersion,
        \DateTimeImmutable $now,
    ): RegistrationRequestKey {
        return new RegistrationRequestKey(
            $ledger->newId(),
            $ownerId,
            self::OPERATION,
            $clientKey,
            $hash,
            $this->manager()->getReference(RegistrationGroup::class, $groupId),
            // The operation result is the attempt identity, not its mutable state.
            ['paymentId' => $paymentId, 'groupId' => $groupId, 'paymentVersion' => $paymentVersion],
            $now,
        );
    }

    private function attempt(string $paymentId): Payment
    {
        $em = $this->manager();
        $em->clear();
        $payment = $em->find(Payment::class, $paymentId);
        if (!$payment instanceof Payment) {
            throw new \LogicException('The prepared payment attempt does not exist.');
        }

        return $payment;
    }

    /**
     * Keeps an unresolved attempt and its original key/body. A concurrent
     * success already stored as pending/succeeded wins over a later failure
     * observed by a replay. A terminal cancellation fact is never reopened.
     */
    private function markUnknown(string $paymentId, ?string $reviewReason): void
    {
        $this->withLockedAttempt($paymentId, static function (Payment $payment, \DateTimeImmutable $now) use ($reviewReason): void {
            if (in_array($payment->getStatus(), [PaymentStatus::Pending, PaymentStatus::Succeeded, PaymentStatus::Failed, PaymentStatus::Expired], true)) {
                return;
            }
            if (PaymentStatus::Created === $payment->getStatus()) {
                $payment->recordUncertainOutcome($now);
            }
            if (null !== $reviewReason) {
                $payment->openReview($reviewReason, $now);
            }
        });
    }

    private function storeGatewayPayment(string $paymentId, GatewayPayment $gateway): void
    {
        $this->withLockedAttempt($paymentId, function (Payment $payment, \DateTimeImmutable $now, array $group, bool $accounted) use ($gateway): void {
            $knownGatewayId = $payment->getGatewayPaymentId();
            if (null !== $knownGatewayId && !hash_equals($knownGatewayId, $gateway->id)) {
                // Two different external payments for one attempt: keep the
                // known fact and make the contradiction diagnosable.
                $payment->openReview('gateway_payment_id_conflict: stored '.$knownGatewayId.' answer '.$gateway->id, $now);

                return;
            }
            if (PaymentStatus::Succeeded === $payment->getStatus()) {
                if ('succeeded' === $gateway->status) {
                    $payment->recordGatewaySucceeded($gateway->id, $gateway->redirectUrl, $gateway->capturedAt, $now);
                }

                return;
            }
            if (in_array($payment->getStatus(), [PaymentStatus::Failed, PaymentStatus::Expired], true)) {
                return;
            }

            match ($gateway->status) {
                'pending' => $payment->recordGatewayPending(
                    $gateway->id,
                    $gateway->redirectUrl ?? throw new \LogicException('A pending gateway payment has no link.'),
                    $now,
                ),
                'succeeded' => $payment->recordGatewaySucceeded($gateway->id, $gateway->redirectUrl, $gateway->capturedAt, $now),
                'canceled' => $payment->recordGatewayDeclined($gateway->id, $gateway->failureCode, $gateway->failureMessage, $gateway->expired, $now),
                default => throw new \LogicException('Unexpected gateway status.'),
            };

            if (PaymentStatus::Pending === $payment->getStatus() && !$this->isCurrentPayable($payment, $group, $now, $accounted)) {
                $payment->releaseOffer($now);
            }
        });
    }

    private function present(string $paymentId, bool $createdHere): GroupPaymentResult
    {
        $output = $this->withLockedAttempt($paymentId, function (Payment $payment, \DateTimeImmutable $now, array $group, bool $accounted): GroupPaymentOutputDTO {
            $payable = $this->isCurrentPayable($payment, $group, $now, $accounted);
            if (!$payable
                && PaymentStatus::Pending === $payment->getStatus()
                && $payment->isOffered()
                && ($accounted || $this->hasKnownSuccess($group))
            ) {
                // Оплата группы стала известна после отправки POST: ссылку снимаем,
                // а попытку, ключ и тело сохраняем для позднего результата.
                $payment->releaseOffer($now);
            }
            $redirectUrl = $payable && PaymentStatus::Pending === $payment->getStatus() ? $payment->getRedirectUrl() : null;

            return new GroupPaymentOutputDTO(
                groupId: $payment->getGroup()->getId(),
                paymentId: $payment->getId(),
                paymentVersion: $payment->getPaymentVersion(),
                currentPaymentVersion: (int) $group['payment_version'],
                attemptNumber: $payment->getAttemptNumber(),
                status: $payment->getStatus()->value,
                amountMinor: Money::wire($payment->getAmountMinor()),
                currency: $payment->getCurrency(),
                holdExpiresAt: $payment->getHoldExpiresAt()->format(\DateTimeInterface::RFC3339),
                redirectUrl: $redirectUrl,
                createdAt: $payment->getCreatedAt()->format(\DateTimeInterface::RFC3339),
            );
        });
        if (!$output instanceof GroupPaymentOutputDTO) {
            throw new \LogicException('The payment presentation did not produce an output DTO.');
        }
        $statusCode = in_array($output->status, [PaymentStatus::Created->value, PaymentStatus::Uncertain->value], true)
            ? 202
            : ($createdHere ? 201 : 200);

        return new GroupPaymentResult($output, $statusCode);
    }

    /**
     * Ссылку предлагает только попытка текущей версии при действующем сроке и
     * без учтённой или известной оплаты группы.
     *
     * @param array<string, mixed> $group
     */
    private function isCurrentPayable(Payment $payment, array $group, \DateTimeImmutable $now, bool $accounted): bool
    {
        $holdExpiresAt = null === $group['hold_expires_at'] ? null : new \DateTimeImmutable((string) $group['hold_expires_at']);

        return !$accounted
            && !$this->hasKnownSuccess($group)
            && $payment->isOffered()
            && $payment->getPaymentVersion() === (int) $group['payment_version']
            && null !== $holdExpiresAt
            && $holdExpiresAt > $now;
    }

    /** @param array<string, mixed> $group */
    private function hasKnownSuccess(array $group): bool
    {
        return null !== $this->payments->knownSuccessAttemptId((string) $group['id']);
    }

    /**
     * Runs one short transaction under the shared event lock. The callback sees
     * the current group row, the locked attempt and the accounted-success fact.
     *
     * @template T
     * @param callable(Payment, \DateTimeImmutable, array<string, mixed>, bool): T $operation
     * @return T
     */
    private function withLockedAttempt(string $paymentId, callable $operation): mixed
    {
        $em = $this->manager();
        $connection = $em->getConnection();
        $connection->beginTransaction();

        try {
            $context = $this->payments->attemptContext($paymentId);
            if (null === $context) {
                throw new \LogicException('The payment attempt does not exist.');
            }
            $event = (new SeatLedger($connection, $em))->lockEvent((string) $context['event_id']);
            if (null === $event) {
                throw new \LogicException('The event of the payment attempt does not exist.');
            }
            $payment = $em->find(Payment::class, $paymentId);
            if (!$payment instanceof Payment) {
                throw new \LogicException('The payment attempt does not exist.');
            }
            // Refresh under a write lock even when the entity is already managed
            // by an earlier step of this request.
            $em->refresh($payment, LockMode::PESSIMISTIC_WRITE);
            $group = $this->payments->group((string) $context['group_id']);
            if (null === $group) {
                throw new \LogicException('The group of the payment attempt does not exist.');
            }
            $accounted = $this->payments->hasAccountedSuccess((string) $context['group_id']);

            $result = $operation($payment, $event->now, $group, $accounted);
            $em->flush();
            $connection->commit();

            return $result;
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->registry->resetManager();

            throw $error;
        }
    }

    private function requestBody(string $paymentId, string $groupId, int $paymentVersion, int $total, string $currency, string $eventTitle): string
    {
        $description = self::gatewayDescription('Оплата заявки — '.$eventTitle);
        $document = [
            'amount' => ['value' => Money::decimal($total), 'currency' => $currency],
            'description' => $description,
            'metadata' => [
                'order_id' => $groupId,
                'payment_attempt_id' => $paymentId,
                'payment_version' => (string) $paymentVersion,
            ],
        ];
        if ('' !== $this->returnUrl) {
            $document['return_url'] = str_replace('{groupId}', $groupId, $this->returnUrl);
        }
        if ('' !== $this->notificationUrl) {
            $document['notification_url'] = $this->notificationUrl;
        }

        return json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * The gateway contract limits the description by JavaScript string length,
     * which counts UTF-16 code units: an astral character takes two. Truncate
     * on code-point boundaries until the compatible bound is met.
     */
    private static function gatewayDescription(string $description): string
    {
        if (self::utf16Length($description) <= 128) {
            return $description;
        }
        $bounded = '';
        foreach (mb_str_split($description) as $character) {
            if (self::utf16Length($bounded.$character) > 128) {
                break;
            }
            $bounded .= $character;
        }

        return $bounded;
    }

    private static function utf16Length(string $value): int
    {
        return intdiv(strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')), 2);
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManager();
        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException('The payment use case requires the ORM entity manager.');
        }

        return $manager;
    }
}
