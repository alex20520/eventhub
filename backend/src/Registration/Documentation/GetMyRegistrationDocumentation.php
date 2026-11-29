<?php

declare(strict_types=1);

namespace App\Registration\Documentation;

use App\Registration\DTO\Output\MyRegistrationResponseOutputDTO;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class GetMyRegistrationDocumentation extends OA\Get
{
    public function __construct()
    {
        parent::__construct(
            path: '/api/v1/{locale}/me/registrations/{registrationId}',
            operationId: 'getMyRegistration',
            summary: 'Получить детали собственного или созданного места',
            description: 'Детали доступны участнику места по подтверждённому email и автору созданной группы; роль администратора или организатора доступ не расширяет. Язык названия мероприятия задаёт только обязательный сегмент пути `locale=ru|en`: query-параметра языка нет, и отсутствующая или неподдерживаемая локаль не маршрутизируется (HTTP 404 до аутентификации). Ответ содержит только это место: имена и email остальных участников группы, общая платёжная ссылка и финансовые сведения соседних мест не выдаются. Неизвестный, недоступный и синтаксически неверный идентификатор возвращают одинаковый HTTP 404 `registration_not_found`. Мероприятие читается из актуальной проекции, включая снятое с публикации, а сохранённая цена и срок брони не заменяются текущими данными события. Просроченная бронь отображается как `expired`, даже если фоновый обработчик ещё не сохранил это состояние; чтение не меняет данные.',
            tags: ['Registrations'],
            security: [['bearerAuth' => []]],
            parameters: [
                new OA\PathParameter(
                    name: 'locale',
                    description: 'Язык названия мероприятия. Допустимы только `ru` и `en`; значения по умолчанию нет.',
                    required: true,
                    schema: new OA\Schema(type: 'string', enum: ['ru', 'en']),
                ),
                new OA\PathParameter(
                    name: 'registrationId',
                    description: 'Идентификатор места. Неверная форма идентификатора не раскрывает причину и даёт тот же 404.',
                    required: true,
                    schema: new OA\Schema(type: 'string'),
                ),
            ],
            responses: [
                new OA\Response(
                    response: 200,
                    description: 'Детали доступного места',
                    headers: [
                        new OA\Header(
                            header: 'Cache-Control',
                            description: 'Запрет кэширования персонального ответа',
                            schema: new OA\Schema(type: 'string', enum: ['no-store']),
                        ),
                    ],
                    content: new OA\JsonContent(ref: new Model(type: MyRegistrationResponseOutputDTO::class, name: 'MyRegistrationResponse')),
                ),
                new OA\Response(
                    response: 401,
                    description: 'Требуется действующая Bearer-сессия: `unauthorized`',
                    headers: [
                        new OA\Header(
                            header: 'Cache-Control',
                            description: 'Запрет кэширования персонального ответа',
                            schema: new OA\Schema(type: 'string', enum: ['no-store']),
                        ),
                    ],
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'),
                ),
                new OA\Response(
                    response: 404,
                    description: 'Место не найдено или недоступно: `registration_not_found`',
                    headers: [
                        new OA\Header(
                            header: 'Cache-Control',
                            description: 'Запрет кэширования персонального ответа',
                            schema: new OA\Schema(type: 'string', enum: ['no-store']),
                        ),
                    ],
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'),
                ),
            ],
        );
    }
}
