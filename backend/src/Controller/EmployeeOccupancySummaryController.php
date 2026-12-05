<?php

declare(strict_types=1);

namespace App\Controller;

use App\Identity\AuthenticationFailure;
use App\Identity\EmployeeFeatureAccess;
use App\Identity\EmployeeFeatureAccessDecision as Decision;
use App\Identity\Participant;
use App\Management\Documentation\GetEmployeeOccupancySummaryDocumentation;
use App\Management\Repository\OccupancySummaryRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class EmployeeOccupancySummaryController extends AbstractController
{
    #[Route('/api/v1/events/{sourceId}/occupancy-summary', name: 'getEmployeeOccupancySummary', methods: ['GET'])]
    #[GetEmployeeOccupancySummaryDocumentation]
    public function __invoke(
        string $sourceId,
        #[CurrentUser] ?Participant $user,
        EmployeeFeatureAccess $access,
        OccupancySummaryRepository $summary,
    ): JsonResponse {
        $decision = $access->decide($user, $sourceId);
        if (Decision::Allowed !== $decision) {
            return match ($decision) {
                Decision::Unauthorized => AuthenticationFailure::error($decision->value, 'Требуется вход.', 401),
                Decision::Unavailable => AuthenticationFailure::error($decision->value, 'Функция недоступна.', 404),
                Decision::Denied => AuthenticationFailure::error($decision->value, 'Доступ к функции запрещён.', 403),
                default => AuthenticationFailure::error('event_not_found', 'Событие не найдено.', 404),
            };
        }

        $result = $summary->read($sourceId);

        return null === $result
            ? AuthenticationFailure::error('event_not_found', 'Событие не найдено.', 404)
            : $this->json($result);
    }
}
