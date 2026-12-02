<?php

declare(strict_types=1);

namespace App\Event;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

#[AsEventListener]
final class EventDetailsCacheListener
{
    public function __invoke(ResponseEvent $event): void
    {
        if ('getEvent' === $event->getRequest()->attributes->get('_route')) {
            $event->getResponse()->headers->set('Cache-Control', 'private, no-store');
        }
    }
}
