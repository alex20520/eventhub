<?php

declare(strict_types=1);

namespace App\Controller;

use App\Identity\AuthenticationFailure;
use App\Identity\Participant;
use App\Management\ManagementParticipants;
use App\Management\ParticipantList;
use App\Management\ParticipantStatusFilter;
use App\Management\EventList;
use App\Management\EventListDocumentation;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[AsController]
final readonly class ManagementEventsController
{
    public function __construct(private EventList $events, private ParticipantList $participants) {}

    #[Route('/api/v1/organizer/events', name: 'listOrganizerEvents', methods: ['GET'])]
    #[EventListDocumentation('organizer')]
    public function organizer(Request $request, #[CurrentUser] ?Participant $user): JsonResponse
    {
        return $this->list($request, $user, 'ROLE_ORGANIZER');
    }

    #[Route('/api/v1/admin/events', name: 'listAdminEvents', methods: ['GET'])]
    #[EventListDocumentation('admin')]
    public function admin(Request $request, #[CurrentUser] ?Participant $user): JsonResponse
    {
        return $this->list($request, $user, 'ROLE_ADMIN');
    }

    #[Route('/api/v1/organizer/events/{sourceId}/participants', name: 'listOrganizerParticipants', methods: ['GET'])]
    #[EventListDocumentation('organizer', participants: true)]
    public function organizerParticipants(string $sourceId, Request $request, #[CurrentUser] ?Participant $user): JsonResponse
    {
        return $this->list($request, $user, 'ROLE_ORGANIZER', $sourceId);
    }

    #[Route('/api/v1/admin/events/{sourceId}/participants', name: 'listAdminParticipants', methods: ['GET'])]
    #[EventListDocumentation('admin', participants: true)]
    public function adminParticipants(string $sourceId, Request $request, #[CurrentUser] ?Participant $user): JsonResponse
    {
        return $this->list($request, $user, 'ROLE_ADMIN', $sourceId);
    }

    private function list(Request $request, ?Participant $user, string $role, ?string $sourceId = null): JsonResponse
    {
        $query = $request->query->all();
        $page = $this->number($query['page'] ?? '1');
        $size = $this->number($query['page_size'] ?? '20');
        $locale = $query['locale'] ?? 'ru';
        $statuses = ParticipantStatusFilter::parse($query['status'] ?? 'confirmed');
        $keys = null === $sourceId ? ['page', 'page_size', 'locale'] : ['page', 'page_size', 'locale', 'status'];
        return match (true) {
            null === $user => AuthenticationFailure::error('unauthorized', 'Требуется вход.', 401),
            !in_array($role, $user->getRoles(), true) => AuthenticationFailure::error('forbidden', 'Доступ запрещён.', 403),
            !$page || !$size || !in_array($locale, ['ru', 'en'], true) || null === $statuses || array_diff(array_keys($query), $keys) !== []
                => AuthenticationFailure::error('invalid_management_query', 'Неверные параметры списка.', 422),
            null !== $sourceId => $this->participantResponse($this->participants->read($sourceId, 'ROLE_ADMIN' === $role ? null : $user->id, $locale, $statuses, $page, $size)),
            default => new JsonResponse($this->events->read('ROLE_ADMIN' === $role ? null : $user->id, $locale, $page, $size)),
        };
    }

    private function participantResponse(ManagementParticipants|int $result): JsonResponse
    {
        return match ($result) {
            403 => AuthenticationFailure::error('forbidden', 'Доступ запрещён.', 403),
            404 => AuthenticationFailure::error('event_not_found', 'Событие не найдено.', 404),
            default => new JsonResponse($result),
        };
    }

    private function number(mixed $value): ?int
    {
        return is_string($value) && preg_match('/^[1-9]\d*$/D', $value) && (int) $value <= 2147483647 ? (int) $value : null;
    }
}
