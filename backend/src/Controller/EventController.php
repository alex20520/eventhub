<?php

declare(strict_types=1);

namespace App\Controller;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class EventController extends AbstractController
{
    #[Route('/api/v1/events/{id}', methods: ['GET'])]
    public function show(string $id, Connection $connection): JsonResponse
    {
        $row = $connection->fetchAssociative('SELECT * FROM event_content WHERE source_id = ?', [$id]);
        if (!$row) {
            return new JsonResponse(['error' => 'event_not_found'], 404);
        }
        return new JsonResponse(['schemaVersion' => 1, 'event' => [
            'sourceId' => $row['source_id'], 'title' => $row['title'], 'description' => $row['description'],
            'startsAt' => (new \DateTimeImmutable($row['starts_at']))->format(\DateTimeInterface::RFC3339),
            'timezone' => $row['timezone'], 'capacity' => (int) $row['capacity'],
        ]]);
    }
}
