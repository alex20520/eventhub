<?php

declare(strict_types=1);

namespace App\Payment;

use App\Error\ErrorResponse;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;

/**
 * Keeps the shared error envelope and the no-store rule for the payment routes.
 * Validation and body-shape failures use 422; authentication stays with the
 * security entry point so a guest still gets 401 before any parsing. The status
 * read has no request body, so it only needs the same 404 envelope.
 */
final class PaymentExceptionListener
{
    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 10)]
    public function respond(ExceptionEvent $event): void
    {
        if (!in_array($event->getRequest()->attributes->get('_route'), ['createGroupPayment', 'getGroupPaymentStatus'], true)) {
            return;
        }
        $error = $event->getThrowable();
        if (!$error instanceof PaymentRejected) {
            if (!$error instanceof ExtraAttributesException && (!$error instanceof HttpExceptionInterface || !in_array($error->getStatusCode(), [400, 415, 422], true))) {
                return;
            }
            $error = PaymentRejected::invalidRequest();
        }
        $response = ErrorResponse::json($error->reason, $error->getMessage(), $error->details, $error->statusCode);
        $response->headers->set('Cache-Control', 'no-store');
        $event->setResponse($response);
    }
}
