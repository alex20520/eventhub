<?php

declare(strict_types=1);

namespace App\Controller;

use App\Event\Documentation\GetEventDocumentation;
use App\Event\Documentation\ListEventsDocumentation;
use App\Event\DTO\Input\EventCatalogInputDTO;
use App\Event\DTO\Input\EventDetailsInputDTO;
use App\Event\DTO\Output\EventNotFoundOutputDTO;
use App\Event\DTO\Output\EventOutputDTO;
use App\Event\DTO\Output\EventResponseOutputDTO;
use App\Event\GetEvent;
use App\Event\ListEvents;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

final class EventController extends AbstractController
{
    #[Route('/api/v1/events', name: 'listEvents', methods: ['GET'])]
    #[ListEventsDocumentation]
    public function list(ListEvents $events, #[MapQueryString(validationFailedStatusCode: 422)] EventCatalogInputDTO $query = new EventCatalogInputDTO()): JsonResponse
    {
        $response = $this->json($events->list($query->page(), $query->city, $query->topic, $query->dateFrom, $query->dateTo, $query->locale, trim($query->query), $query->availableOnly(), $query->pageSize()));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/api/v1/events/{sourceId}', name: 'getEvent', methods: ['GET'])]
    #[GetEventDocumentation]
    public function show(string $sourceId, GetEvent $getEvent, #[MapQueryString(validationFailedStatusCode: 422)] EventDetailsInputDTO $query = new EventDetailsInputDTO()): JsonResponse
    {
        $event = $getEvent->get($sourceId);
        if (null === $event || !$event->published) {
            return $this->json(new EventNotFoundOutputDTO(), 404);
        }

        return $this->json(new EventResponseOutputDTO(EventOutputDTO::fromEvent($event, $query->locale)));
    }
}
