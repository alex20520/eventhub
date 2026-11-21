<?php

declare(strict_types=1);

namespace App\Controller;

use App\Health\CheckReadiness;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class HealthController extends AbstractController
{
    #[Route('/health', methods: ['GET'])]
    public function health(): JsonResponse
    {
        return new JsonResponse(['status' => 'ok']);
    }

    #[Route('/ready', methods: ['GET'])]
    public function ready(CheckReadiness $readiness): JsonResponse
    {
        if ($readiness->isReady()) {
            return new JsonResponse(['status' => 'ready', 'database' => 'ok']);
        }

        return new JsonResponse(['status' => 'unavailable', 'database' => 'unavailable'], 503);
    }
}
