<?php

declare(strict_types=1);

namespace App\Controller;

use App\Event\Integration\Bitrix\ContentNotification;
use App\Event\Integration\Bitrix\ImportJobQueue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Attribute\Route;

final class BitrixNotificationController extends AbstractController
{
    private const ROUTE = 'bitrix_content_notification';

    public function __construct(#[Autowire(env: 'BITRIX_API_SECRET')] private readonly string $secret) {}

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 8)]
    public function authenticate(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (self::ROUTE !== $request->attributes->get('_route')) {
            return;
        }

        if ('' === $this->secret || !hash_equals($this->secret, $request->headers->get('X-Integration-Secret', ''))) {
            $event->setResponse(new JsonResponse(['error' => 'unauthorized'], 401));
        }
    }

    #[Route('/_internal/bitrix/content-notifications', name: self::ROUTE, methods: ['POST'], format: 'json')]
    public function accept(#[MapRequestPayload] ContentNotification $notification, ImportJobQueue $queue): JsonResponse
    {
        if (!$queue->enqueue($notification)) {
            return $this->json(['error' => 'event_id_conflict'], 409);
        }

        return $this->json(['status' => 'accepted'], 202);
    }
}
