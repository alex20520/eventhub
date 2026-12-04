<?php

declare(strict_types=1);

namespace App\Registration;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Персональные ответы кабинета не кешируются. Заголовок ставится и на отказ,
 * который возникает до контроллера (например, 401 без действующей сессии),
 * поэтому он не зависит от того, какая ветка обработки построила ответ.
 */
final class MyRegistrationsCacheListener
{
    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -10)]
    public function respond(ResponseEvent $event): void
    {
        if (!in_array($event->getRequest()->attributes->get('_route'), ['listCabinetEvents', 'listMyRegistrations', 'getMyRegistration', 'getMyRegistrationGroup', 'getMyEventRegistration', 'getMyActiveEventRegistration'], true)) {
            return;
        }
        $event->getResponse()->headers->set('Cache-Control', 'no-store');
    }
}
