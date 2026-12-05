<?php

declare(strict_types=1);

namespace App\Controller;

use App\Error\ErrorResponse;
use App\Identity\AuthenticationFailure;
use App\Identity\Participant;
use App\Identity\Repository\OrganizerAssignmentRepository;
use App\Management\{ParticipantExport, ParticipantExportDocumentation, RegistrationTimeline};
use OpenApi\Attributes as OA;
use App\Management\ManagementParticipants;
use App\Management\ParticipantList;
use App\Management\ParticipantStatusFilter;
use App\Management\EventList;
use App\Management\EventListDocumentation;
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[AsController]
final readonly class ManagementEventsController
{
    public function __construct(
        private EventList $events,
        private ParticipantList $participants,
        private OrganizerAssignmentRepository $assignments,
    ) {}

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

    #[Route('/api/v1/organizer/events/{sourceId}/participants/export', name: 'exportOrganizerParticipants', methods: ['GET'])]
    #[ParticipantExportDocumentation('organizer')]
    #[Route('/api/v1/admin/events/{sourceId}/participants/export', name: 'exportAdminParticipants', methods: ['GET'])]
    #[ParticipantExportDocumentation('admin')]
    public function export(string $sourceId, Request $request, #[CurrentUser] ?Participant $user, ParticipantExport $export): Response
    {
        $scope = 'exportAdminParticipants' === $request->attributes->get('_route') ? 'admin' : 'organizer';
        if (null === $user) {
            return AuthenticationFailure::error('unauthorized', 'Требуется вход.', 401);
        }
        if (!in_array('ROLE_'.strtoupper($scope), $user->getRoles(), true)) {
            return AuthenticationFailure::error('forbidden', 'Доступ запрещён.', 403);
        }
        $requestId = ErrorResponse::requestId();
        try {
            return $export->prepare($sourceId, $user->id, $scope, $request->query->all(), $requestId);
        } catch (\Throwable) {
            return ErrorResponse::json('export_unavailable', 'Не удалось подготовить выгрузку.', [], 503, $requestId);
        }
    }

    #[Route('/api/v1/admin/registrations/{registrationId}/history', name: 'getRegistrationHistory', methods: ['GET'])]
    #[OA\Get(path: '/api/v1/admin/registrations/{registrationId}/history', operationId: 'getRegistrationHistory',
        summary: 'Получить историю места', security: [['bearerAuth' => []]], tags: ['Management'],
        parameters: [
            new OA\Parameter(name: 'registrationId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 2147483647)),
            new OA\Parameter(name: 'page_size', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 2147483647)),
            new OA\Parameter(name: 'locale', in: 'query', schema: new OA\Schema(type: 'string', enum: ['ru', 'en'])),
        ], responses: [
            new OA\Response(response: 200, description: 'Место и история', content: new OA\JsonContent(ref: '#/components/schemas/RegistrationHistoryPage')),
            new OA\Response(response: 401, description: 'Ошибка запроса', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 403, description: 'Ошибка запроса', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Ошибка запроса', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Ошибка запроса', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ])]
    public function history(
        string $registrationId,
        Request $request,
        #[CurrentUser] ?Participant $user,
        RegistrationTimeline $timeline,
    ): JsonResponse {
        if (null === $user) {
            return AuthenticationFailure::error('unauthorized', 'Требуется вход.', 401);
        }
        if (!in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return AuthenticationFailure::error('forbidden', 'Доступ запрещён.', 403);
        }
        if (!$timeline->exists($registrationId)) {
            return AuthenticationFailure::error('registration_not_found', 'Запись не найдена.', 404);
        }
        $query = $request->query->all();
        $page = $this->number($query['page'] ?? '1');
        $size = $this->number($query['page_size'] ?? '20');
        $locale = $query['locale'] ?? 'ru';
        if (!$page || !$size || !in_array($locale, ['ru', 'en'], true) || array_diff(array_keys($query), ['page', 'page_size', 'locale'])) {
            return AuthenticationFailure::error('invalid_management_query', 'Неверные параметры истории.', 422);
        }
        $history = $timeline->page($user, $registrationId, $locale, $page, $size);
        if (null === $history) {
            return AuthenticationFailure::error('registration_not_found', 'Запись не найдена.', 404);
        }
        return new JsonResponse($history);
    }

    private function list(Request $request, ?Participant $user, string $role, ?string $sourceId = null): JsonResponse
    {
        if (null === $user) {
            return AuthenticationFailure::error('unauthorized', 'Требуется вход.', 401);
        }
        if (!in_array($role, $user->getRoles(), true)) {
            return AuthenticationFailure::error('forbidden', 'Доступ запрещён.', 403);
        }
        if (null !== $sourceId) {
            $allowed = $this->assignments->canReadEvent($sourceId, 'ROLE_ADMIN' === $role ? null : $user->id);
            if (true !== $allowed) {
                return $this->participantResponse(null === $allowed ? 404 : 403);
            }
        }
        $query = $request->query->all();
        $page = $this->number($query['page'] ?? '1');
        $size = $this->number($query['page_size'] ?? '20');
        $locale = $query['locale'] ?? 'ru';
        $statuses = ParticipantStatusFilter::parse($query['status'] ?? 'confirmed');
        $keys = null === $sourceId ? ['page', 'page_size', 'locale'] : ['page', 'page_size', 'locale', 'status'];
        return match (true) {
            !$page || !$size || !in_array($locale, ['ru', 'en'], true) || null === $statuses || array_diff(array_keys($query), $keys) !== []
                => AuthenticationFailure::error('invalid_management_query', 'Неверные параметры списка.', 422),
            null !== $sourceId => $this->participantResponse($this->participants->read($sourceId, 'ROLE_ADMIN' === $role ? null : $user->id, $locale, $statuses, $page, $size, $user)),
            default => new JsonResponse($this->events->read('ROLE_ADMIN' === $role ? null : $user->id, $locale, $page, $size, $user)),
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
