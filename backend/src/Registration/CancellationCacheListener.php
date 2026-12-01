<?php

declare(strict_types=1);

namespace App\Registration;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/** Ответ отмены персонален: no-store ставится и на 401 до контроллера. */
final class CancellationCacheListener
{
    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -10)]
    public function respond(ResponseEvent $event): void
    {
        if ('cancelRegistration' !== $event->getRequest()->attributes->get('_route')) {
            return;
        }
        $event->getResponse()->headers->set('Cache-Control', 'no-store');
    }
}
