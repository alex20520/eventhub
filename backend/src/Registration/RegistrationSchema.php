<?php

declare(strict_types=1);

namespace App\Registration;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/**
 * Identity remains DBAL-owned. Describe cross-module foreign keys in the ORM
 * schema as well, so migrations neither drop them nor recreate Identity.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class RegistrationSchema
{
    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        $schema = $event->getSchema();
        foreach ([
            ['registration_group', 'created_by', 'fk_registration_group_created_by', 'RESTRICT'],
            ['registration', 'created_by', 'fk_registration_created_by', 'RESTRICT'],
            ['registration', 'participant_id', 'fk_registration_participant', 'SET NULL'],
            ['registration_request_key', 'owner_id', 'fk_registration_request_key_owner', 'CASCADE'],
            ['registration_history', 'actor_id', 'fk_registration_history_actor', 'RESTRICT'],
            ['registration_cancellation', 'actor_id', 'fk_registration_cancellation_actor', 'RESTRICT'],
        ] as [$table, $column, $name, $onDelete]) {
            if ($schema->hasTable($table)) {
                $schema->getTable($table)->addForeignKeyConstraint('identity_user', [$column], ['id'], ['onDelete' => $onDelete], $name);
            }
        }
    }
}
