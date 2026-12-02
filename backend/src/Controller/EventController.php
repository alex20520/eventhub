<?php

declare(strict_types=1);

namespace App\Controller;

use App\Event\Documentation\GetEventDocumentation;
use App\Event\Documentation\ListEventsDocumentation;
use App\Event\DTO\Input\EventCatalogInputDTO;
use App\Event\DTO\Output\EventNotFoundOutputDTO;
use App\Event\DTO\Output\EventOutputDTO;
use App\Event\DTO\Output\EventResponseOutputDTO;
use App\Event\DTO\Output\EventUnpublishedOutputDTO;
use App\Event\EventDetailsAccess;
use App\Event\GetEvent;
use App\Event\ListEvents;
use App\Identity\Participant;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class EventController extends AbstractController
{
    #[Route('/api/v1/{locale}/events', name: 'listEvents', methods: ['GET'], requirements: ['locale' => 'ru|en'])]
    #[ListEventsDocumentation]
    public function list(string $locale, ListEvents $events, #[MapQueryString(validationFailedStatusCode: 422)] EventCatalogInputDTO $query = new EventCatalogInputDTO()): JsonResponse
    {
        $response = $this->json($events->list($query->page(), $query->city, $query->topic, $query->dateFrom, $query->dateTo, $locale, trim($query->query), $query->availableOnly(), $query->pageSize()));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/api/v1/{locale}/events/{sourceId}', name: 'getEvent', methods: ['GET'], requirements: ['locale' => 'ru|en', 'sourceId' => '.+'])]
    #[GetEventDocumentation]
    public function show(string $locale, string $sourceId, GetEvent $getEvent, EventDetailsAccess $access, #[CurrentUser] ?Participant $user): JsonResponse
    {
        $event = $getEvent->get($sourceId);
        if (null === $event) {
            return $this->json(new EventNotFoundOutputDTO(), 404);
        }
        if (!$event->published && !$access->canReadUnpublished($sourceId, $user)) {
            return $this->json(new EventUnpublishedOutputDTO());
        }

        return $this->json(new EventResponseOutputDTO(EventOutputDTO::fromEvent($event, $locale), unpublished: !$event->published));
    }
}
