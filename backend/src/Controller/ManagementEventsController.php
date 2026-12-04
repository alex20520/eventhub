<?php

declare(strict_types=1);

namespace App\Controller;

use App\Identity\AuthenticationFailure;
use App\Identity\Participant;
use App\Management\EventList;
use App\Management\EventListDocumentation;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[AsController]
final readonly class ManagementEventsController
{
    public function __construct(private EventList $events) {}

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

    private function list(Request $request, ?Participant $user, string $role): JsonResponse
    {
        $query = $request->query->all();
        $page = $this->number($query['page'] ?? '1');
        $size = $this->number($query['page_size'] ?? '20');
        $locale = $query['locale'] ?? 'ru';
        return match (true) {
            null === $user => AuthenticationFailure::error('unauthorized', 'Требуется вход.', 401),
            !in_array($role, $user->getRoles(), true) => AuthenticationFailure::error('forbidden', 'Доступ запрещён.', 403),
            !$page || !$size || !in_array($locale, ['ru', 'en'], true) || array_diff(array_keys($query), ['page', 'page_size', 'locale']) !== []
                => AuthenticationFailure::error('invalid_management_query', 'Неверные параметры списка.', 422),
            default => new JsonResponse($this->events->read('ROLE_ADMIN' === $role ? null : $user->id, $locale, $page, $size)),
        };
    }

    private function number(mixed $value): ?int
    {
        return is_string($value) && preg_match('/^[1-9]\d*$/D', $value) && (int) $value <= 2147483647 ? (int) $value : null;
    }
}
