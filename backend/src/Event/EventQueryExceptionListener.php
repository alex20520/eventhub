<?php

declare(strict_types=1);

namespace App\Event;

use App\Error\ErrorResponse;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class EventQueryExceptionListener
{
    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 10)]
    public function respond(ExceptionEvent $event): void
    {
        if (!in_array($event->getRequest()->attributes->get('_route'), ['listEvents', 'getEvent'], true)) {
            return;
        }
        $error = $event->getThrowable();
        if (!$error instanceof HttpExceptionInterface || 422 !== $error->getStatusCode() || !$error->getPrevious() instanceof ValidationFailedException) {
            return;
        }
        $response = ErrorResponse::json('invalid_event_query', 'Проверьте параметры события.', status: 422);
        $response->headers->set('Cache-Control', 'no-store');
        $event->setResponse($response);
    }
}
