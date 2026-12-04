<?php

declare(strict_types=1);

namespace App\Registration\Documentation;

use App\Registration\DTO\Input\CabinetEventsInputDTO;
use App\Registration\DTO\Output\CabinetEventsResponseOutputDTO;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class ListCabinetEventsDocumentation extends OA\Get
{
    public function __construct()
    {
        parent::__construct(
            path: '/api/v1/{locale}/me/cabinet-events',
            operationId: 'listCabinetEvents',
            summary: 'Получить страницу карточек кабинета и счётчики периодов',
            description: 'Права определяются подтверждённым email места или авторством группы; служебные роли выдачу не расширяют. В каждом периоде автор получает одну карточку группы, участник — отдельную карточку своего места. Отменённые места образуют период cancelled, остальные относятся к past при конце события (или начале без конца) не позднее момента чтения, иначе к current. В смешанной группе карточка присутствует в каждом подходящем периоде. Счётчики и totalItems считают одинаковые карточки до пагинации. Полный состав авторских групп на странице возвращается в groups, включая отменённые и истёкшие места. Карточка представляет последнее созданное место группы в выбранном периоде; сортировка — по createdAt по убыванию, затем по registrationId по возрастанию. Все данные, включая профиль по последнему собственному месту, читаются из одного снимка с общими серверными часами.',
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
                    description: 'Число карточек на странице, от 1 до 100. По умолчанию 20.',
                    schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 20),
                ),
                new OA\QueryParameter(
                    name: 'period',
                    description: 'Период мероприятий. По умолчанию `current`.',
                    schema: new OA\Schema(type: 'string', enum: CabinetEventsInputDTO::PERIODS, default: 'current'),
                ),
            ],
            responses: [
                new OA\Response(
                    response: 200,
                    description: 'Страница карточек с полными группами, профилем и счётчиками всех периодов',
                    headers: [
                        new OA\Header(
                            header: 'Cache-Control',
                            description: 'Запрет кэширования персонального ответа',
                            schema: new OA\Schema(type: 'string', enum: ['no-store']),
                        ),
                    ],
                    content: new OA\JsonContent(ref: new Model(type: CabinetEventsResponseOutputDTO::class, name: 'CabinetEventsResponse')),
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
