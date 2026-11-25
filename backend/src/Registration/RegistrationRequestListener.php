<?php

declare(strict_types=1);

namespace App\Registration;

use App\Identity\Participant;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final readonly class RegistrationRequestListener
{
    public function __construct(private Security $security, private RegistrationThrottle $throttle)
    {
    }

    #[AsEventListener(event: KernelEvents::CONTROLLER)]
    public function throttle(ControllerEvent $event): void
    {
        if (!$event->isMainRequest() || 'createRegistrationGroup' !== $event->getRequest()->attributes->get('_route')) {
            return;
        }
        $user = $this->security->getUser();
        if (!$user instanceof Participant) {
            throw new \LogicException('The registration firewall must authenticate before controller resolution.');
        }
        $this->throttle->assertAllowed($user->id, $event->getRequest()->getClientIp() ?? 'unknown');
    }
}
