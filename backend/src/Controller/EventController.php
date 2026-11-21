<?php

declare(strict_types=1);

namespace App\Controller;

use App\Event\Documentation\GetEventDocumentation;
use App\Event\DTO\Output\EventNotFoundOutputDTO;
use App\Event\DTO\Output\EventOutputDTO;
use App\Event\DTO\Output\EventResponseOutputDTO;
use App\Event\GetEvent;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class EventController extends AbstractController
{
    #[Route('/api/v1/events/{sourceId}', methods: ['GET'])]
    #[GetEventDocumentation]
    public function show(string $sourceId, GetEvent $getEvent): JsonResponse
    {
        $event = $getEvent->get($sourceId);
        if (null === $event || !$event->published) {
            return $this->json(new EventNotFoundOutputDTO(), 404);
        }

        return $this->json(new EventResponseOutputDTO(EventOutputDTO::fromEvent($event)));
    }
}
