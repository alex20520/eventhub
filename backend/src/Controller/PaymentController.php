<?php

declare(strict_types=1);

namespace App\Controller;

use App\Identity\Participant;
use App\Payment\CreateGroupPayment;
use App\Payment\Documentation\CreateGroupPaymentDocumentation;
use App\Payment\Documentation\GetGroupPaymentStatusDocumentation;
use App\Payment\DTO\Input\CreateGroupPaymentInputDTO;
use App\Payment\GetGroupPaymentStatus;
use App\Payment\PaymentRejected;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Serializer\Encoder\JsonDecode;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

final class PaymentController extends AbstractController
{
    #[Route('/api/v1/registration-groups/{groupId}/payments', name: 'createGroupPayment', methods: ['POST'], format: 'json')]
    #[CreateGroupPaymentDocumentation]
    public function create(
        string $groupId,
        Request $request,
        #[CurrentUser] Participant $user,
        #[MapRequestPayload(acceptFormat: 'json', serializationContext: [
            AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
            JsonDecode::ASSOCIATIVE => false,
        ])]
        CreateGroupPaymentInputDTO $input,
        CreateGroupPayment $create,
    ): JsonResponse {
        $key = $request->headers->get('Idempotency-Key');
        if (null !== $key && mb_strlen($key) > 200) {
            throw PaymentRejected::invalidRequest('Idempotency-Key must not exceed 200 characters.');
        }
        $paymentVersion = $input->paymentVersion;
        if (!is_int($paymentVersion) || $paymentVersion < 1) {
            // The mixed property lets the validator reject non-integers before
            // any float-to-int coercion can lose precision.
            throw PaymentRejected::invalidRequest();
        }
        $result = $create->create(
            $user,
            $groupId,
            $paymentVersion,
            null === $key || '' === trim($key) ? null : $key,
        );

        return $this->json($result->payment, $result->statusCode);
    }

    #[Route('/api/v1/registration-groups/{groupId}/payment-status', name: 'getGroupPaymentStatus', methods: ['GET'], format: 'json')]
    #[GetGroupPaymentStatusDocumentation]
    public function status(
        string $groupId,
        #[CurrentUser] Participant $user,
        GetGroupPaymentStatus $get,
    ): JsonResponse {
        $response = $this->json($get->read($user, $groupId));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
