<?php

declare(strict_types=1);

namespace App\Controller;

use App\Payment\AcceptGatewayNotification;
use App\Payment\DTO\Input\GatewayNotificationInputDTO;
use App\Payment\Integration\Gateway\GatewayNotificationAuthentication;
use App\Payment\Integration\Gateway\GatewayNotificationWire;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\Encoder\JsonDecode;

/**
 * The one internal callback the supplied gateway posts its signed notifications to.
 *
 * It is not a product operation: there is no locale segment, no participant
 * session and no public variant. The signature of the exact body bytes is
 * verified on the request event before this action and before the payload is
 * bound, so the action only hands the authenticated document to the use case.
 */
final class PaymentNotificationController extends AbstractController
{
    #[Route('/_internal/payment/notifications', name: GatewayNotificationAuthentication::ROUTE, methods: ['POST'], format: 'json')]
    public function accept(
        Request $request,
        #[MapRequestPayload(acceptFormat: 'json', serializationContext: [
            JsonDecode::ASSOCIATIVE => false,
        ])]
        GatewayNotificationInputDTO $notification,
        AcceptGatewayNotification $accept,
    ): JsonResponse {
        return $this->json(
            $accept->accept(
                $notification,
                $request->getContent(),
                $request->headers->get(GatewayNotificationWire::EVENT_ID_HEADER, ''),
            ),
            202,
        );
    }
}
