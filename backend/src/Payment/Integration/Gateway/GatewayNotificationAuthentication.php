<?php

declare(strict_types=1);

namespace App\Payment\Integration\Gateway;

use App\Payment\GatewayNotificationRejected;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Authenticates the one internal gateway callback before anything else happens.
 *
 * The gateway cannot hold a participant session, so the delivery is not
 * authenticated by a bearer token: the HMAC-SHA256 signature of the exact
 * request bytes with the shared gateway secret is the only trust anchor. The
 * check runs on the raw body, in constant time, and before the document is
 * parsed or stored, so an unsigned or foreign delivery never reaches the
 * serializer, the database or a log entry.
 */
final readonly class GatewayNotificationAuthentication
{
    /** Route name of the single internal callback; it has no public variant. */
    public const string ROUTE = 'acceptGatewayNotification';

    public function __construct(
        #[Autowire(env: 'PAYMENT_GATEWAY_SECRET')]
        private string $secret,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 8)]
    public function authenticate(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (self::ROUTE !== $request->attributes->get('_route')) {
            return;
        }

        $signature = (string) $request->headers->get(GatewayNotificationWire::SIGNATURE_HEADER);
        if (!$this->signatureMatches($request->getContent(), $signature)) {
            // Only the fact of the refusal is reported; neither the signature
            // nor the body is echoed or logged.
            throw GatewayNotificationRejected::invalidSignature();
        }
    }

    private function signatureMatches(string $rawBody, string $signature): bool
    {
        if ('' === $this->secret || 1 !== preg_match(GatewayNotificationWire::SIGNATURE_PATTERN, $signature)) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $rawBody, $this->secret), $signature);
    }
}
