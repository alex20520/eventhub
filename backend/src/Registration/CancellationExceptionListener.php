<?php

declare(strict_types=1);

namespace App\Registration;

use App\Error\ErrorResponse;
use App\Registration\Exception\CancellationRejected;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/** Отказы отмены возвращаются общим конвертом с кодом операции. */
final class CancellationExceptionListener
{
    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 10)]
    public function respond(ExceptionEvent $event): void
    {
        if ('cancelRegistration' !== $event->getRequest()->attributes->get('_route')) {
            return;
        }
        $error = $event->getThrowable();
        if (!$error instanceof CancellationRejected) {
            return;
        }
        $response = ErrorResponse::json($error->reason, $error->getMessage(), $error->details, $error->statusCode);
        $response->headers->set('Cache-Control', 'no-store');
        $event->setResponse($response);
    }
}
