<?php

declare(strict_types=1);

namespace App\Controller;

use App\Error\ErrorResponse;
use App\Identity\Participant;
use App\Registration\CancelRegistration;
use App\Registration\CreateRegistration;
use App\Registration\Documentation\CancelRegistrationDocumentation;
use App\Registration\Documentation\CreateRegistrationDocumentation;
use App\Registration\Documentation\GetMyActiveEventRegistrationDocumentation;
use App\Registration\Documentation\GetMyEventRegistrationDocumentation;
use App\Registration\Documentation\GetMyRegistrationDocumentation;
use App\Registration\Documentation\GetMyRegistrationGroupDocumentation;
use App\Registration\Documentation\ListCabinetEventsDocumentation;
use App\Registration\Documentation\ListMyRegistrationsDocumentation;
use App\Registration\DTO\Input\CabinetEventsInputDTO;
use App\Registration\DTO\Input\CreateRegistrationInputDTO;
use App\Registration\DTO\Input\MyRegistrationsInputDTO;
use App\Registration\DTO\Input\RegistrationParticipantInputDTO;
use App\Registration\DTO\Output\CancelRegistrationResponseOutputDTO;
use App\Registration\DTO\Output\RegistrationOutputDTO;
use App\Registration\Exception\CancellationRejected;
use App\Registration\Exception\RegistrationRejected;
use App\Registration\GetMyActiveEventRegistration;
use App\Registration\GetMyEventRegistration;
use App\Registration\GetMyRegistration;
use App\Registration\GetMyRegistrationGroup;
use App\Registration\ListCabinetEvents;
use App\Registration\ListMyRegistrations;
use App\Registration\ReadCancellationFinancialState;
use App\Registration\SeatParticipant;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\Encoder\JsonDecode;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

final class RegistrationController extends AbstractController
{
    #[Route('/api/v1/me/events/{eventId}/registration', name: 'getMyActiveEventRegistration', methods: ['GET'], format: 'json')]
    #[IsGranted('ROLE_PARTICIPANT')]
    #[GetMyActiveEventRegistrationDocumentation]
    public function ownActiveForEvent(
        string $eventId,
        #[CurrentUser] Participant $user,
        GetMyActiveEventRegistration $get,
    ): JsonResponse {
        $response = $this->json($get->find($user, $eventId));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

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
        if (null === $input->registrationMode && $request->getPayload()->has('registrationMode')) {
            throw RegistrationRejected::malformedBody('registrationMode must be self or group.');
        }
        $result = $create->create(
            $user->id, $user->email, $input->eventId,
            array_map(static fn (RegistrationParticipantInputDTO $seat): SeatParticipant => new SeatParticipant(trim($seat->name), $seat->email), $input->participants),
            null === $key || '' === trim($key) ? null : $key,
            $input->registrationMode,
        );
        $response = $this->json(RegistrationOutputDTO::fromResult($result), $result->replayed ? 200 : 201);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/api/v1/registrations/{registrationId}/cancellation', name: 'cancelRegistration', methods: ['POST'], format: 'json')]
    #[IsGranted('ROLE_PARTICIPANT')]
    #[CancelRegistrationDocumentation]
    public function cancel(
        string $registrationId,
        Request $request,
        #[CurrentUser] Participant $user,
        CancelRegistration $cancel,
        ReadCancellationFinancialState $financial,
    ): JsonResponse {
        // Команда не принимает тело: исполнитель, сумма и момент отмены
        // определяются сессией и серверными часами. Для multipart/form-data
        // PHP разбирает тело в $_POST и $_FILES до Symfony, поэтому getContent()
        // там пуст. Content-Length обнаруживает тело и при пустых полях и файлах.
        if (0 < (int) $request->headers->get('Content-Length') || '' !== $request->getContent() || [] !== $request->request->all() || 0 < $request->files->count()) {
            throw CancellationRejected::invalidRequest();
        }
        $result = $cancel->cancel($user, $registrationId, $request->headers->get('Idempotency-Key'));
        $state = $financial->enrich([['registration_id' => $result->registrationId]])[0]['financial'];
        $response = $this->json(CancelRegistrationResponseOutputDTO::fromResult($result, $state));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/api/v1/{locale}/me/cabinet-events', name: 'listCabinetEvents', methods: ['GET'], format: 'json', requirements: ['locale' => 'ru|en'])]
    #[IsGranted('ROLE_PARTICIPANT')]
    #[ListCabinetEventsDocumentation]
    public function cabinetEvents(
        string $locale,
        #[CurrentUser] Participant $user,
        ListCabinetEvents $list,
        #[MapQueryString(validationFailedStatusCode: 422)] CabinetEventsInputDTO $query = new CabinetEventsInputDTO(),
    ): JsonResponse {
        return $this->json($list->list($user, $query, $locale), context: [AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true]);
    }

    #[Route('/api/v1/{locale}/me/registrations', name: 'listMyRegistrations', methods: ['GET'], format: 'json', requirements: ['locale' => 'ru|en'])]
    #[IsGranted('ROLE_PARTICIPANT')]
    #[ListMyRegistrationsDocumentation]
    public function list(
        string $locale,
        #[CurrentUser] Participant $user,
        ListMyRegistrations $list,
        #[MapQueryString(validationFailedStatusCode: 422)] MyRegistrationsInputDTO $query = new MyRegistrationsInputDTO(),
    ): JsonResponse {
        $response = $this->json($list->list($user, $query, $locale));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/api/v1/{locale}/me/registrations/{registrationId}', name: 'getMyRegistration', methods: ['GET'], format: 'json', requirements: ['locale' => 'ru|en'])]
    #[IsGranted('ROLE_PARTICIPANT')]
    #[GetMyRegistrationDocumentation]
    public function show(
        string $locale,
        string $registrationId,
        #[CurrentUser] Participant $user,
        GetMyRegistration $get,
    ): JsonResponse {
        $registration = $get->find($user, $registrationId, $locale);
        if (null === $registration) {
            // Чужой, неизвестный и синтаксически неверный идентификаторы
            // неразличимы: ответ не раскрывает существование места.
            $response = ErrorResponse::json('registration_not_found', 'Запись не найдена.', status: 404);
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        }
        $response = $this->json($registration);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/api/v1/{locale}/me/event-registrations/{groupId}', name: 'getMyEventRegistration', methods: ['GET'], format: 'json', requirements: ['locale' => 'ru|en'])]
    #[IsGranted('ROLE_PARTICIPANT')]
    #[GetMyEventRegistrationDocumentation]
    public function showEventRegistration(
        string $locale,
        string $groupId,
        #[CurrentUser] Participant $user,
        GetMyEventRegistration $get,
    ): JsonResponse {
        $projection = $get->find($user, $groupId, $locale);

        return null === $projection
            ? ErrorResponse::json('registration_group_not_found', 'Группа заявок не найдена.', status: 404)
            : $this->json($projection);
    }

    #[Route('/api/v1/{locale}/me/registration-groups/{groupId}', name: 'getMyRegistrationGroup', methods: ['GET'], format: 'json', requirements: ['locale' => 'ru|en'])]
    #[IsGranted('ROLE_PARTICIPANT')]
    #[GetMyRegistrationGroupDocumentation]
    public function showGroup(
        string $locale,
        string $groupId,
        #[CurrentUser] Participant $user,
        GetMyRegistrationGroup $get,
    ): JsonResponse {
        $group = $get->find($user, $groupId, $locale);
        if (null === $group) {
            // Чужая, неизвестная и синтаксически неверная группа неразличимы:
            // ответ не раскрывает ни существование, ни состав группы.
            $response = ErrorResponse::json('registration_group_not_found', 'Группа заявок не найдена.', status: 404);
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        }
        $response = $this->json($group);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
