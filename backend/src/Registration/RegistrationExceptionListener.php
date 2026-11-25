<?php

declare(strict_types=1);

namespace App\Registration;

use App\Error\ErrorResponse;
use App\Registration\Exception\RegistrationRejected;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;

final class RegistrationExceptionListener
{
    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 10)]
    public function respond(ExceptionEvent $event): void
    {
        if ('createRegistrationGroup' !== $event->getRequest()->attributes->get('_route')) {
            return;
        }
        $error = $event->getThrowable();
        if (!$error instanceof RegistrationRejected) {
            if (!$error instanceof ExtraAttributesException && (!$error instanceof HttpExceptionInterface || !in_array($error->getStatusCode(), [400, 415, 422], true))) {
                return;
            }
            $error = RegistrationRejected::malformedBody('Укажите событие и от одного до пяти участников с именем и email.');
        }
        $response = ErrorResponse::json($error->reason, $error->getMessage(), $error->details, $error->statusCode);
        if (429 === $error->statusCode) {
            $response->headers->set('Retry-After', (string) $error->details['retry_after']);
        }
        $response->headers->set('Cache-Control', 'no-store');
        $event->setResponse($response);
    }
}
