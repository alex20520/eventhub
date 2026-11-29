<?php

declare(strict_types=1);

namespace App\Registration\Documentation;

use App\Registration\DTO\Input\MyRegistrationsInputDTO;
use App\Registration\DTO\Output\MyRegistrationsResponseOutputDTO;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class ListMyRegistrationsDocumentation extends OA\Get
{
    public function __construct()
    {
        parent::__construct(
            path: '/api/v1/{locale}/me/registrations',
            operationId: 'listMyRegistrations',
            summary: 'Получить список собственных и созданных мест',
            description: 'Личный кабинет показывает объединение мест по подтверждённому email текущего пользователя и мест созданных им групп; роль администратора или организатора выдачу не расширяет. Язык названия мероприятия задаёт только обязательный сегмент пути `locale=ru|en`: query-параметра языка нет, и отсутствующая или неподдерживаемая локаль не маршрутизируется (HTTP 404 до аутентификации). Период определяется концом мероприятия, а при его отсутствии — началом: `past` включает точное совпадение с моментом чтения, `current` содержит остальные события, `all` не ограничивает период. Статус отмены или оплаты сам по себе период не меняет. `items` и `totalItems` относятся к одной выборке. Бесплатное место возвращает `amountMinor=0` и `currency=null`; просроченная бронь отображается как `expired`, даже если фоновый обработчик ещё не сохранил это состояние.',
            tags: ['Registrations'],
            security: [['bearerAuth' => []]],
            parameters: [
                new OA\PathParameter(
                    name: 'locale',
                    description: 'Язык названия мероприятия. Допустимы только `ru` и `en`; значения по умолчанию нет.',
                    required: true,
                    schema: new OA\Schema(type: 'string', enum: ['ru', 'en']),
                ),
                new OA\QueryParameter(
                    name: 'page',
                    description: 'Номер страницы, заданный десятичными цифрами.',
                    schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 2147483647, default: 1),
                ),
                new OA\QueryParameter(
                    name: 'page_size',
                    description: 'Размер страницы. При отсутствии используется 20.',
                    schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 2147483647, default: MyRegistrationsInputDTO::DEFAULT_PAGE_SIZE),
                ),
                new OA\QueryParameter(
                    name: 'period',
                    description: 'Период мероприятий. По умолчанию `current`.',
                    schema: new OA\Schema(type: 'string', enum: MyRegistrationsInputDTO::PERIODS, default: MyRegistrationsInputDTO::PERIOD_CURRENT),
                ),
            ],
            responses: [
                new OA\Response(
                    response: 200,
                    description: 'Страница доступных мест с общим числом мест после проверки прав и фильтра периода',
                    headers: [
                        new OA\Header(
                            header: 'Cache-Control',
                            description: 'Запрет кэширования персонального ответа',
                            schema: new OA\Schema(type: 'string', enum: ['no-store']),
                        ),
                    ],
                    content: new OA\JsonContent(ref: new Model(type: MyRegistrationsResponseOutputDTO::class, name: 'MyRegistrationsResponse')),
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
                    response: 422,
                    description: 'Некорректные параметры списка: `invalid_registration_query`',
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
