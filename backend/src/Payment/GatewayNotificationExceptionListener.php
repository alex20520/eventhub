<?php

declare(strict_types=1);

namespace App\Payment;

use App\Error\ErrorResponse;
use App\Payment\Integration\Gateway\GatewayNotificationAuthentication;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;

/**
 * Keeps the shared error envelope for the internal gateway callback.
 *
 * A signature refusal, a malformed document and a contradiction with stored
 * facts use the same envelope as the rest of the API, with stable codes and a
 * safe `details.reason`. Binding failures of the framework (wrong content type,
 * unreadable JSON, violated constraints) are reported as an invalid document so
 * the gateway sees no internal details and retries nothing that could change
 * data.
 */
final class GatewayNotificationExceptionListener
{
    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 10)]
    public function respond(ExceptionEvent $event): void
    {
        if (GatewayNotificationAuthentication::ROUTE !== $event->getRequest()->attributes->get('_route')) {
            return;
        }
        $error = $event->getThrowable();
        if (!$error instanceof GatewayNotificationRejected) {
            if (!$error instanceof ExtraAttributesException && (!$error instanceof HttpExceptionInterface || !in_array($error->getStatusCode(), [400, 415, 422], true))) {
                return;
            }
            $error = GatewayNotificationRejected::invalidDocument();
        }
        $event->setResponse(ErrorResponse::json($error->reason, $error->getMessage(), $error->details, $error->statusCode));
    }
}
