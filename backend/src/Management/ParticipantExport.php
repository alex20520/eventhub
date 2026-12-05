<?php

declare(strict_types=1);

namespace App\Management;

use App\Error\ErrorResponse;
use App\Identity\AuthenticationFailure;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Log\{LoggerInterface, NullLogger};
use Symfony\Component\HttpFoundation\{Response, StreamedResponse};
use Symfony\Component\Lock\LockFactory;

final readonly class ParticipantExport
{
    public function __construct(
        private Connection $db,
        private LockFactory $locks,
        private ExportAudit $audit,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    private function event(string $event, string $actor, string $scope): array|Response
    {
        $row = $this->db->fetchAssociative("SELECT timezone, statement_timestamp() AS at,
            CASE WHEN EXISTS (SELECT 1 FROM identity_user u WHERE u.id = ?
                AND jsonb_exists(u.roles::jsonb, ?) AND (? = 'admin' OR EXISTS (
                    SELECT 1 FROM organizer_assignment a WHERE a.event_id = e.source_id
                    AND a.organizer_source_id = u.organizer_source_id
                ))
            ) THEN 1 ELSE 0 END AS permitted FROM event_content e WHERE source_id = ?", [$actor, 'ROLE_'.strtoupper($scope), $scope, $event]);
        if (false === $row) {
            return AuthenticationFailure::error('event_not_found', 'Событие не найдено.', 404);
        }
        return (int) $row['permitted'] === 1 ? $row : AuthenticationFailure::error('forbidden', 'Доступ запрещён.', 403);
    }

    public function prepare(string $event, string $actor, string $scope, array $query, ?string $requestId = null): Response
    {
        $requestId ??= ErrorResponse::requestId();
        $lock = null;
        $locked = false;
        $stream = null;
        $id = null;
        $error = null;
        $cleanupFailures = [];
        $phase = 'access';
        try {
            $access = $this->event($event, $actor, $scope);
            if ($access instanceof Response) {
                return $access;
            }
            $statuses = ParticipantStatusFilter::parse($query['status'] ?? 'confirmed');
            if (null === $statuses || array_diff(array_keys($query), ['status'])) {
                return AuthenticationFailure::error('invalid_management_query', 'Неверные параметры выгрузки.', 422);
            }
            $phase = 'lock_acquire';
            // Освобождаем явно: повторный вызов из деструктора может заменить первичную ошибку.
            $lock = $this->locks->createLock("participant-export/$actor/$event", autoRelease: false);
            $locked = $lock->acquire();
            if (!$locked) {
                return AuthenticationFailure::error('export_in_progress', 'Выгрузка уже выполняется.', 409);
            }
            $phase = 'audit_start';
            $id = $this->audit->start($actor, $event, $scope, $statuses, $access['timezone']);
            $phase = 'snapshot';
            $this->db->beginTransaction();
            $this->db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $snapshot = $this->event($event, $actor, $scope);
            if ($snapshot instanceof Response) {
                $phase = 'snapshot_rollback';
                $this->db->rollBack();
                $phase = 'audit_failed';
                $this->audit->failed($id);
                return $snapshot;
            }
            $phase = 'csv_open';
            $stream = fopen('php://temp/maxmemory:2097152', 'w+b');
            $phase = 'csv_header';
            $header = "e-mail;имя;дата записи;статус записи\r\n";
            if (!$stream || fwrite($stream, $header) !== strlen($header)) {
                throw new \RuntimeException('csv_header_failed');
            }
            $phase = 'csv_rows';
            $count = $this->writeRows($stream, $event, $snapshot, $statuses);
            $phase = 'csv_rewind';
            $bytes = ftell($stream);
            if (false === $bytes || !rewind($stream)) {
                throw new \RuntimeException('csv_stream_failed');
            }
            $phase = 'snapshot_commit';
            $this->db->commit();
            $phase = 'audit_generated';
            $this->audit->generated($id, $snapshot['timezone'], $snapshot['at'], $count, $bytes);
            $phase = 'response';
            $file = $stream;
            $response = new StreamedResponse(static function () use ($file): void {
                try {
                    fpassthru($file);
                } finally {
                    fclose($file);
                }
            }, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store',
                'Content-Disposition' => "attachment; filename=\"participants-$id.csv\"", 'Content-Length' => (string) $bytes]);
            $stream = null;
            return $response;
        } catch (\Throwable $failure) {
            $error = $failure;
            try {
                if ($this->db->isTransactionActive()) {
                    $this->db->rollBack();
                }
            } catch (\Throwable) {
                $cleanupFailures[] = 'rollback';
            }
            try {
                if (null !== $id) {
                    $this->audit->failed($id);
                }
            } catch (\Throwable) {
                $cleanupFailures[] = 'audit_failed';
            }
        } finally {
            foreach ([
                'stream_close' => static function () use ($stream): void {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                },
                'lock_release' => static function () use ($lock, $locked): void {
                    if ($locked) {
                        $lock->release();
                    }
                },
            ] as $cleanupPhase => $cleanup) {
                try {
                    $cleanup();
                } catch (\Throwable $failure) {
                    if (null === $error) {
                        $error = $failure;
                        $phase = $cleanupPhase;
                    } else {
                        $cleanupFailures[] = $cleanupPhase;
                    }
                }
            }
            if (null !== $error) {
                // Не передаём исключение логгеру: сообщение, trace и SQL могут содержать персональные данные.
                try {
                    $this->logger->error('participant_export_failed requestId={requestId} exportId={exportId} phase={phase} reason={reason} cleanupFailures={cleanupFailures}', [
                        'requestId' => $requestId,
                        'exportId' => $id,
                        'phase' => $phase,
                        'reason' => match (true) {
                            $error instanceof \Doctrine\DBAL\Exception => 'database_error',
                            $error instanceof \Error => 'programming_error',
                            $error instanceof \RuntimeException => 'runtime_error',
                            default => 'exception',
                        },
                        'cleanupFailures' => implode(',', $cleanupFailures),
                    ]);
                } catch (\Throwable) {
                    // Сбой диагностики не должен заменять первичную причину отказа.
                }
                throw $error;
            }
        }
    }

    private function writeRows($stream, string $event, array $snapshot, array $statuses): int
    {
        $zone = new \DateTimeZone($snapshot['timezone']);
        $count = 0;
        $cursor = [];
        do {
            $after = $cursor ? 'AND (created_at,id) > (:created,:id)' : '';
            $effective = ParticipantStatusFilter::effectiveSql(':at');
            $rows = $this->db->fetchAllAssociative("SELECT id, created_at, participant_email_snapshot, participant_name_snapshot,
                $effective AS effective_status FROM registration WHERE event_id=:event AND ($effective) IN (:statuses)
                $after ORDER BY created_at,id LIMIT 1000", $cursor + ['event' => $event, 'at' => $snapshot['at'], 'statuses' => $statuses],
                ['statuses' => ArrayParameterType::STRING]);
            foreach ($rows as $row) {
                $date = (new \DateTimeImmutable($row['created_at']))->setTimezone($zone)->format('d.m.Y H:i');
                ParticipantCsvWriter::write($stream, [$row['participant_email_snapshot'], $row['participant_name_snapshot'],
                    $date, $row['effective_status']]);
                ++$count;
                $cursor = ['created' => $row['created_at'], 'id' => $row['id']];
            }
        } while (count($rows) === 1000);
        return $count;
    }
}
