<?php

declare(strict_types=1);

namespace App\Management;

use Doctrine\DBAL\Connection;

final readonly class ExportAudit
{
    public function __construct(private Connection $db) {}

    /** @param list<string> $statuses */
    public function start(string $actor, string $event, string $scope, array $statuses, string $timezone): string
    {
        return $this->db->fetchOne(
            "INSERT INTO export_audit(actor_id,event_id,route_scope,statuses,timezone,state)
             VALUES (?,?,?,?,?,'started') RETURNING id",
            [$actor, $event, $scope, implode(',', $statuses), $timezone],
        );
    }

    public function generated(string $id, string $zone, string $at, int $rows, int $bytes): void
    {
        $updated = $this->db->executeStatement(
            "UPDATE export_audit SET state='generated', generated_at=statement_timestamp(),
             timezone=?, calculated_at=?, row_count=?, byte_count=? WHERE id=? AND state='started'",
            [$zone, $at, $rows, $bytes, $id],
        );
        if (1 !== (int) $updated) {
            throw new \RuntimeException('csv_audit_failed');
        }
    }

    public function failed(string $id): void
    {
        $this->db->executeStatement("UPDATE export_audit SET state='failed', error_code='export_unavailable' WHERE id=? AND state='started'", [$id]);
    }
}
