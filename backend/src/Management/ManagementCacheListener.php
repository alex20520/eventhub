<?php

declare(strict_types=1);

namespace App\Management;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/** Отказ по недействительному Bearer формируется до вызова контроллера. */
final class ManagementCacheListener
{
    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -10)]
    public function respond(ResponseEvent $event): void
    {
        if (!in_array($event->getRequest()->attributes->get('_route'), ['getEmployeeOccupancySummary', 'exportOrganizerParticipants', 'exportAdminParticipants', 'getRegistrationHistory', 'listOrganizerEvents', 'listAdminEvents', 'listOrganizerParticipants', 'listAdminParticipants'], true)) {
            return;
        }
        $event->getResponse()->headers->set('Cache-Control', 'private, no-store');
    }
}
