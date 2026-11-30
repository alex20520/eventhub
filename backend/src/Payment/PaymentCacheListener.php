<?php

declare(strict_types=1);

namespace App\Payment;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A payment answer is personal and time-sensitive, including 401/404/409 and
 * gateway failures produced outside the controller. No shared cache may keep it.
 */
final class PaymentCacheListener
{
    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -10)]
    public function respond(ResponseEvent $event): void
    {
        if (!in_array($event->getRequest()->attributes->get('_route'), ['createGroupPayment', 'getGroupPaymentStatus'], true)) {
            return;
        }
        $event->getResponse()->headers->set('Cache-Control', 'no-store');
    }
}
