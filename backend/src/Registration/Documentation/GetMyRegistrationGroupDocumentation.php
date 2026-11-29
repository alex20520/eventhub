<?php

declare(strict_types=1);

namespace App\Registration\Documentation;

use App\Registration\DTO\Output\MyRegistrationGroupResponseOutputDTO;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class GetMyRegistrationGroupDocumentation extends OA\Get
{
    public function __construct()
    {
        parent::__construct(
            path: '/api/v1/{locale}/me/registration-groups/{groupId}',
            operationId: 'getMyRegistrationGroup',
            summary: 'Получить полный состав созданной группы заявок',
            description: 'Полную группу видит только её автор по сохранённому авторству заявки; участие в отдельном месте группы и роли администратора или организатора доступ к составу не дают. Язык названия мероприятия задаёт только обязательный сегмент пути `locale=ru|en`: query-параметра языка нет, и отсутствующая или неподдерживаемая локаль не маршрутизируется (HTTP 404 до аутентификации). Неизвестный, чужой и синтаксически неверный идентификатор возвращают одинаковый HTTP 404 `registration_group_not_found`. В ответе полный состав с сохранёнными ценами, первоначальный срок брони и актуальное мероприятие с датой, поясом и названием на выбранном языке; сумма считается по сохранённым ценам оставшихся мест, отменённые и истёкшие места в неё не входят. Просроченная бронь отображается как `expired` по моменту чтения; чтение не меняет данные.',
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
                    name: 'groupId',
                    description: 'Идентификатор группы заявок. Неверная форма идентификатора не раскрывает причину и даёт тот же 404.',
                    required: true,
                    schema: new OA\Schema(type: 'string'),
                ),
            ],
            responses: [
                new OA\Response(
                    response: 200,
                    description: 'Группа автора с полным составом',
                    headers: [
                        new OA\Header(
                            header: 'Cache-Control',
                            description: 'Запрет кэширования персонального ответа',
                            schema: new OA\Schema(type: 'string', enum: ['no-store']),
                        ),
                    ],
                    content: new OA\JsonContent(ref: new Model(type: MyRegistrationGroupResponseOutputDTO::class, name: 'MyRegistrationGroupResponse')),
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
                    description: 'Группа не найдена или недоступна: `registration_group_not_found`',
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
