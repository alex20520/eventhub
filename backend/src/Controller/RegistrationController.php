<?php

declare(strict_types=1);

namespace App\Controller;

use App\Identity\Participant;
use App\Registration\CreateRegistration;
use App\Registration\Documentation\CreateRegistrationDocumentation;
use App\Registration\DTO\Input\CreateRegistrationInputDTO;
use App\Registration\DTO\Input\RegistrationParticipantInputDTO;
use App\Registration\DTO\Output\RegistrationOutputDTO;
use App\Registration\Exception\RegistrationRejected;
use App\Registration\SeatParticipant;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Serializer\Encoder\JsonDecode;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

final class RegistrationController extends AbstractController
{
    #[Route('/api/v1/registrations', name: 'createRegistrationGroup', methods: ['POST'], format: 'json')]
    #[CreateRegistrationDocumentation]
    public function create(
        Request $request,
        #[CurrentUser] Participant $user,
        #[MapRequestPayload(acceptFormat: 'json', serializationContext: [
            AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
            JsonDecode::ASSOCIATIVE => false,
        ])]
        CreateRegistrationInputDTO $input,
        CreateRegistration $create,
    ): JsonResponse {
        $key = $request->headers->get('Idempotency-Key');
        if (null !== $key && mb_strlen($key) > 200) {
            throw RegistrationRejected::malformedBody('Idempotency-Key must not exceed 200 characters.');
        }
        $result = $create->create(
            $user->id, $user->email, $input->eventId,
            array_map(static fn (RegistrationParticipantInputDTO $seat): SeatParticipant => new SeatParticipant(trim($seat->name), $seat->email), $input->participants),
            null === $key || '' === trim($key) ? null : $key,
        );
        $response = $this->json(RegistrationOutputDTO::fromResult($result), $result->replayed ? 200 : 201);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
