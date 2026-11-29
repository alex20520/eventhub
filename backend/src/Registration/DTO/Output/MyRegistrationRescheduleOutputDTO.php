<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use OpenApi\Attributes as OA;

/**
 * Последний принятый перенос начала мероприятия в персональных чтениях.
 *
 * Оба момента передаются как абсолютные ISO 8601 значения в поясах своих
 * принятых снимков (`oldTimezone` и `newTimezone`), поэтому последующая правка
 * только пояса события не переписывает исторический факт. Доли секунды не
 * отбрасываются: формат отдельный от остальных моментов API.
 */
#[OA\Schema(required: ['oldStartsAt', 'newStartsAt', 'oldTimezone', 'newTimezone'])]
final readonly class MyRegistrationRescheduleOutputDTO
{
    public function __construct(
        #[OA\Property(format: 'date-time', description: 'Прежнее начало в поясе oldTimezone.')]
        public string $oldStartsAt,
        #[OA\Property(format: 'date-time', description: 'Новое начало в поясе newTimezone.')]
        public string $newStartsAt,
        #[OA\Property(description: 'IANA-пояс принятого снимка до переноса.')]
        public string $oldTimezone,
        #[OA\Property(description: 'IANA-пояс принятого снимка после переноса.')]
        public string $newTimezone,
    ) {
    }

    /**
     * Строка проекции содержит присоединённый перенос события; без строки
     * записанного переноса нет и возвращается null.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): ?self
    {
        if (null === ($row['reschedule_old_starts_at'] ?? null)) {
            return null;
        }

        return new self(
            oldStartsAt: self::formatMoment(
                new \DateTimeImmutable((string) $row['reschedule_old_starts_at']),
                (string) $row['reschedule_old_timezone'],
            ),
            newStartsAt: self::formatMoment(
                new \DateTimeImmutable((string) $row['reschedule_new_starts_at']),
                (string) $row['reschedule_new_timezone'],
            ),
            oldTimezone: (string) $row['reschedule_old_timezone'],
            newTimezone: (string) $row['reschedule_new_timezone'],
        );
    }

    /**
     * ISO 8601 с явным смещением и только значимыми долями секунды: принятые
     * снимки с точностью до секунды не получают выдуманного `.000`, а более
     * точное значение не усекается. Глобальный формат дат не меняется.
     */
    private static function formatMoment(\DateTimeImmutable $moment, string $timezone): string
    {
        $local = $moment->setTimezone(new \DateTimeZone($timezone));
        $fraction = rtrim($local->format('u'), '0');

        return $local->format('Y-m-d\TH:i:s')
            .('' === $fraction ? '' : '.'.$fraction)
            .$local->format('P');
    }
}
