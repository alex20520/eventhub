<?php

declare(strict_types=1);

namespace App\Payment;

use App\Payment\Entity\Payment;
use App\Payment\Entity\Refund;
use App\Payment\Repository\PaymentRepository;
use App\Payment\Repository\RefundRepository;
use App\Registration\Entity\Registration;
use App\Registration\Repository\SeatLedger;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Сохраняет намерение возврата, не отправляя возврат.
 *
 * Сценарий вызывается в той же транзакции, что и решение по местам позднего
 * списания или отмены: своей транзакцией он не владеет, не фиксирует чужую и
 * не обращается к шлюзу или SMTP. Если транзакцию открывает он сам, она
 * закрывается только здесь; при вызове внутри чужой единицы работы строки
 * возврата становятся её частью, поэтому откат вызывающего не оставляет
 * частичного решения.
 *
 * Блокировки берутся в общем порядке платёжных сценариев: строка мероприятия,
 * затем попытка платежа, затем возвраты этого платежа. Строка платежа
 * блокируется запросом `FOR UPDATE` из репозитория. В транзакции вызывающего
 * незафиксированные изменения платежа (подтверждение списания, учёт успеха,
 * решение по местам) сохраняются и являются источником истины: вызывающий
 * обязан загрузить и проверить свою управляемую сущность платежа под общей
 * блокировкой мероприятия до вызова. Под блокировкой SQL-запросами читаются
 * неизменяемая разбивка попытки, суммы уже назначенных и выполненных возвратов
 * по платежу и по каждому месту и снимок списанной суммы. Повтор той же доли
 * возвращает сохранённое намерение с прежними ключом и телом POST, а второе
 * основание не возвращает ту же списанную долю повторно: гонка и перезапуск
 * не назначают второй возврат.
 *
 * Без транзакции вызывающего сценарий открывает и закрывает свою. В этом
 * режиме своей единицы работы у вызывающего нет, поэтому сущность платежа
 * перечитывается под взятой блокировкой и решение принимается по
 * зафиксированному списанию, даже если сущность уже была в identity map.
 *
 * Внешний возврат, восстановление неизвестного ответа и применение
 * уведомлений выполняются отдельными задачами 2.6 и 2.7.
 *
 * Сценарий требует только факта списания: какую именно попытку группа
 * учитывает и какая доля ей положена, решают задачи 2.1 и 3.x. Валюта и время
 * списания берутся из платежа, а сумма приходит готовым решением вызывающего.
 */
final class ReserveRefundIntent
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly PaymentRepository $payments,
        private readonly RefundRepository $refunds,
    ) {
    }

    /**
     * Сохраняет намерение возврата или возвращает уже сохранённое по этой доле.
     *
     * Вызывается в активной транзакции вызывающего: его незафиксированные
     * изменения платежа (списание, учёт успеха, решение по местам) сохраняются
     * и входят в ту же единицу работы; вызывающий загружает и проверяет свою
     * сущность платежа под общей блокировкой мероприятия. Без активной
     * транзакции сценарий открывает свою и перечитывает платёж под блокировкой,
     * поэтому решение принимается по зафиксированному списанию.
     *
     * @throws RefundRejected когда платёж не списан или сумма нарушает границы доли и платежа
     */
    public function reserve(RefundRequest $request): RefundIntentResult
    {
        $manager = $this->manager();
        $connection = $manager->getConnection();
        $ownsTransaction = !$connection->isTransactionActive();
        if ($ownsTransaction) {
            $connection->beginTransaction();
        }

        try {
            $result = $this->store($request, $manager, $ownsTransaction);
            // Намерение входит в единицу работы вызывающего: сброс до возврата
            // управления делает строку видимой в его транзакции, а её откат
            // удаляет намерение целиком.
            $manager->flush();
            if ($ownsTransaction) {
                $connection->commit();
            }

            return $result;
        } catch (\Throwable $error) {
            // Транзакция и менеджер вызывающего остаются его решением:
            // откатывается и восстанавливается только собственный участок.
            if ($ownsTransaction) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
                $this->registry->resetManager();
            }

            throw $error;
        }
    }

    private function store(RefundRequest $request, EntityManagerInterface $manager, bool $ownsTransaction): RefundIntentResult
    {
        $context = $this->payments->attemptContext($request->paymentId);
        if (null === $context) {
            throw RefundRejected::paymentNotFound();
        }

        $ledger = new SeatLedger($manager->getConnection(), $manager);
        $event = $ledger->lockEvent((string) $context['event_id']);
        if (null === $event) {
            throw RefundRejected::paymentNotFound();
        }

        // Строка платежа блокируется после мероприятия: все возвраты одного
        // платежа выстраиваются в очередь, а SQL-проверки читают одно состояние
        // денег. Запрос блокировки живёт в репозитории.
        if (!$this->payments->lockAttempt($request->paymentId)) {
            throw RefundRejected::paymentNotFound();
        }
        $payment = $manager->find(Payment::class, $request->paymentId);
        if (!$payment instanceof Payment) {
            throw RefundRejected::paymentNotFound();
        }
        if ($ownsTransaction) {
            // Своя транзакция: решение принимается по зафиксированному
            // списанию, поэтому сущность перечитывается под блокировкой, даже
            // если она уже была в identity map. В транзакции вызывающего этого
            // не делаем: его незафиксированные изменения — источник истины.
            $manager->refresh($payment);
        }

        $shareKey = Refund::shareKey($request->reason, $request->registrationId);
        $stored = $this->refunds->findByShare($payment->getId(), $shareKey);
        if (null !== $stored) {
            // Повтор доли не пересобирает ключ и тело POST и не создаёт вторую
            // операцию: возвращается сохранённый результат.
            $refund = $manager->find(Refund::class, $stored['id']);
            if (!$refund instanceof Refund) {
                throw new \LogicException('Сохранённое намерение возврата не найдено.');
            }
            if ($refund->getAmountMinor() !== $request->amountMinor) {
                throw RefundRejected::sameShareWithDifferentAmount($refund->getAmountMinor(), $request->amountMinor);
            }

            return new RefundIntentResult($refund, false);
        }

        $this->assertCanReserve($payment, $request);

        $refund = Refund::reserve(
            $ledger->newId(),
            $payment,
            null === $request->registrationId ? null : $manager->getReference(Registration::class, $request->registrationId),
            $request->reason,
            $request->amountMinor,
            $this->idempotencyKey($payment->getId(), $shareKey),
            $this->requestBody($payment, $request->reason, $request->amountMinor),
            $event->now,
        );
        $manager->persist($refund);

        return new RefundIntentResult($refund, true);
    }

    /**
     * Проверяет списание, долю и границы сумм до создания строки.
     *
     * Полный возврат платежа возможен только на всю списанную сумму, когда по
     * платежу нет других возвратов: иначе он сложился бы с возвратами долей
     * сверх списанного. Возврат доли сверяется со снимком места и не может
     * сосуществовать с полным возвратом платежа. Одна физическая доля
     * возвращается один раз: сумма назначенных и выполненных возвратов по месту
     * не превышает его снимок даже под другим основанием. Общая сумма возвратов
     * остаётся ограниченной списанным платежом.
     */
    private function assertCanReserve(Payment $payment, RefundRequest $request): void
    {
        if ($request->amountMinor <= 0) {
            throw RefundRejected::invalidAmount($request->amountMinor);
        }
        if (PaymentStatus::Succeeded !== $payment->getStatus()
            || null === $payment->getCapturedAt()
            || null === $payment->getGatewayPaymentId()
        ) {
            throw RefundRejected::paymentNotCaptured();
        }

        $scope = $request->reason->scope();
        if (RefundScope::Seat === $scope) {
            if (null === $request->registrationId) {
                throw RefundRejected::scopeMismatch($request->reason, null);
            }
            $shareAmount = $this->snapshotShareAmount($payment->getId(), $request->registrationId);
            if (null === $shareAmount) {
                throw RefundRejected::shareNotInPayment($request->registrationId);
            }
            if ($request->amountMinor > $shareAmount) {
                throw RefundRejected::amountExceedsShare($request->amountMinor, $shareAmount);
            }
            $assignedToSeat = $this->refunds->committedSeatAmountMinor($payment->getId(), $request->registrationId);
            if ($assignedToSeat > PHP_INT_MAX - $request->amountMinor
                || $assignedToSeat + $request->amountMinor > $shareAmount
            ) {
                throw RefundRejected::amountExceedsSeatShare($request->amountMinor, $shareAmount, $assignedToSeat);
            }
            if ($this->refunds->hasScope($payment->getId(), RefundScope::Payment)) {
                throw RefundRejected::shareExcludedByWholePaymentRefund();
            }
        } else {
            if (null !== $request->registrationId) {
                throw RefundRejected::scopeMismatch($request->reason, $request->registrationId);
            }
            if ($request->amountMinor !== $payment->getAmountMinor()) {
                throw RefundRejected::wholePaymentAmountMismatch($request->amountMinor, $payment->getAmountMinor());
            }
            if ($this->refunds->hasAny($payment->getId())) {
                throw RefundRejected::wholePaymentOverlapsAssignedRefunds();
            }
        }

        $assigned = $this->refunds->committedAmountMinor($payment->getId());
        if ($assigned > PHP_INT_MAX - $request->amountMinor
            || $assigned + $request->amountMinor > $payment->getAmountMinor()
        ) {
            throw RefundRejected::amountExceedsPayment($request->amountMinor, $payment->getAmountMinor(), $assigned);
        }
    }

    /**
     * Списанная доля места из неизменяемой разбивки попытки.
     *
     * Возврат сверяется со снимком попытки, а не с текущей ценой мероприятия,
     * поэтому последующая правка цены в Битриксе его не меняет.
     */
    private function snapshotShareAmount(string $paymentId, string $registrationId): ?int
    {
        foreach ($this->payments->attemptSeats($paymentId) as $seat) {
            if ($seat['registration_id'] === $registrationId) {
                return $seat['snapshot_amount_minor'];
            }
        }

        return null;
    }

    /**
     * Устойчивый ключ операции возврата.
     *
     * Ключ выводится из платежа и доли, поэтому одинаковый запрос в другом
     * процессе или после перезапуска получает тот же ключ, а разные доли —
     * разные ключи. Длина ограничена контрактом шлюза (64 символа).
     */
    private function idempotencyKey(string $paymentId, string $shareKey): string
    {
        return 'eh-r-'.substr(hash('sha256', $paymentId.'|'.$shareKey), 0, 40);
    }

    /**
     * Точные байты будущего POST возврата.
     *
     * Тело собирается один раз и хранится вместе с ключом: повтор и
     * восстановление неизвестного результата отправляют те же байты.
     */
    private function requestBody(Payment $payment, RefundReason $reason, int $amountMinor): string
    {
        return json_encode([
            'payment_id' => $payment->getGatewayPaymentId(),
            'amount' => ['value' => Money::decimal($amountMinor), 'currency' => $payment->getCurrency()],
            'description' => $reason->description(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManager();
        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException('Сценарий возврата требует ORM-менеджер сущностей.');
        }

        return $manager;
    }
}
