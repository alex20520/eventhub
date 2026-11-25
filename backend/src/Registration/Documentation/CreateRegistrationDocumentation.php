<?php

declare(strict_types=1);

namespace App\Registration\Documentation;

use App\Registration\DTO\Input\CreateRegistrationInputDTO;
use App\Registration\DTO\Output\RegistrationOutputDTO;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class CreateRegistrationDocumentation extends OA\Post
{
    public function __construct()
    {
        parent::__construct(
            path: '/api/v1/registrations',
            operationId: 'createRegistrationGroup',
            summary: 'Создать именную заявку на одно или несколько мест события',
            description: 'От одного до пяти участников и не более пяти активных мест автора на событие по всем заявкам. Принимается весь список или ни одного места. Платная запись закрывается ровно за 15 минут до начала. Бесплатная доступна до начала и подтверждается сразу. Сначала проверяются Bearer-сессия и частота (12 запросов автора и 40 источника в минуту), затем тело и ключ. Повтор возвращает неизменяемый результат создания, даже после истечения, отмены или оплаты, и не продлевает резерв.',
            tags: ['Registrations'],
            security: [['bearerAuth' => []]],
            parameters: [
                new OA\HeaderParameter(
                    name: 'Idempotency-Key',
                    required: false,
                    description: 'Ключ повтора в области автора и операции создания заявки. Ключ не расходуется: то же тело возвращает прежний результат, другое — конфликт.',
                    schema: new OA\Schema(type: 'string', maxLength: 200),
                ),
            ],
            requestBody: new OA\RequestBody(
                required: true,
                content: new OA\JsonContent(ref: new Model(type: CreateRegistrationInputDTO::class, name: 'RegistrationCreateRequest')),
            ),
            responses: [
                new OA\Response(
                    response: 201,
                    description: 'Заявка принята: места заняты, для платной заявки установлен общий срок резерва',
                    content: new OA\JsonContent(ref: new Model(type: RegistrationOutputDTO::class, name: 'RegistrationResponse')),
                ),
                new OA\Response(
                    response: 200,
                    description: 'Исходное тело создания, включая порядок мест, статусы создания, цены и срок, независимо от текущего состояния заявки',
                    content: new OA\JsonContent(ref: new Model(type: RegistrationOutputDTO::class, name: 'RegistrationResponse')),
                ),
                new OA\Response(
                    response: 401,
                    description: 'Требуется действующая Bearer-сессия',
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'),
                ),
                new OA\Response(
                    response: 404,
                    description: 'Событие не найдено',
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'),
                ),
                new OA\Response(
                    response: 409,
                    description: 'Отказ записи: `no_seats` с `details.available`, `already_registered`, `registration_not_open`, `registration_closed`, `capacity_conflict`, `representative_limit_exceeded` с целыми `details.limit` и `details.remaining`, либо `idempotency_key_conflict` для другого тела под тем же ключом',
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'),
                ),
                new OA\Response(
                    response: 422,
                    description: 'Некорректная форма запроса или непредставимая целочисленная сумма группы: `invalid_registration_request`, в том числе список участников вне диапазона 1–5; повтор email — `duplicate_participant`',
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'),
                ),
                new OA\Response(
                    response: 429,
                    description: 'Исчерпан лимит частоты заявок для автора или источника: `rate_limited` с `details.retry_after` в секундах',
                    headers: [new OA\Header(header: 'Retry-After', description: 'Минимальная задержка повтора в секундах.', schema: new OA\Schema(type: 'integer', minimum: 1))],
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'),
                ),
            ],
        );
    }
}
