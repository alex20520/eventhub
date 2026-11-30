<?php

declare(strict_types=1);

namespace App\Payment\Documentation;

use App\Payment\DTO\Output\GroupPaymentStatusOutputDTO;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class GetGroupPaymentStatusDocumentation extends OA\Get
{
    public function __construct()
    {
        parent::__construct(
            path: '/api/v1/registration-groups/{groupId}/payment-status',
            operationId: 'getGroupPaymentStatus',
            summary: 'Прочитать состояние оплаты заявки',
            description: 'Чтение доступно только автору заявки по Bearer-сессии; роль администратора или организатора права оплаты не добавляет. Локаль в пути этой операции не участвует. Гость получает 401 `unauthorized`; чужая, неизвестная и синтаксически неверная группа дают одинаковый 404 `registration_group_not_found`. Все ответы и ошибки операции запрещают кеширование (Cache-Control: no-store). Чтение ничего не создаёт и никуда не обращается: нет POST в шлюз, нет восстановления прежней попытки, нет ключа идемпотентности, нет опроса шлюза, нет блокировок, подтверждений мест, продления брони и работы фонового истечения. Ответ — один снимок базы: текущая версия состава `paymentVersion`, сохранённые цены мест и сумма текущего оплачиваемого состава в копейках без float, первоначальный `holdExpiresAt` (null для бесплатной заявки), места с сохранённым и действующим на момент чтения состоянием, видимый финансовый факт попытки и не более одного действующего предложения оплаты. Бесплатная и истёкшая заявка читаются так же, как действующая. Просроченная бронь показывается как `expired` по моменту чтения даже при остановленном воркере истечения; сохранённые места при этом не меняются. Отменённые места остаются в составе, но не входят в сумму; у просроченной брони сумма 0, а сохранённые цены мест остаются информационными. `payment` = null означает отсутствие сохранённых попыток и не равен состояниям `created`/`uncertain`. Видимый факт выбирается по приоритету: сначала учтённая попытка, затем записанный или уже принятый подписанный успех, ждущий применения, затем неразрешённая `created`/`uncertain` попытка, затем предлагаемая попытка текущей версии или последняя сохранённая; это отображение существующих фактов, а не выбор единственного учтённого платежа группы (3.2) и не подтверждение мест. `status` — внешний факт попытки, а не подтверждение мест; успех без `accountedAt` ждёт применения подписанного уведомления, а `signedSuccessReceivedAt` показывает уже принятый подписанный успех. Возвратов в этой поставке нет, поэтому их состояния не возвращаются. `offer` = null означает, что платить сейчас нечем или нельзя: ссылка всегда берётся у фактически предлагаемой попытки текущей версии и не выдаётся, если истёк исходный срок, нет оплачиваемых мест, а также если у любой попытки группы есть учтённая или известная оплата (включая ожидающую применения) или неразрешённое состояние `created`/`uncertain`. Пустое предложение не является поводом обратиться к шлюзу из GET.',
            tags: ['Payments'],
            security: [['bearerAuth' => []]],
            parameters: [
                new OA\PathParameter(
                    name: 'groupId',
                    description: 'Идентификатор группы заявок. Чужой, неизвестный и некорректный ID неразличимы и дают 404.',
                    required: true,
                    schema: new OA\Schema(type: 'string'),
                ),
            ],
            responses: [
                new OA\Response(
                    response: 200,
                    description: 'Снимок состояния оплаты заявки: состав, сохранённые суммы, первоначальный срок, финансовый факт попытки и действующее предложение.',
                    headers: [
                        new OA\Header(
                            header: 'Cache-Control',
                            description: 'Запрет кэширования персонального и изменчивого ответа',
                            schema: new OA\Schema(type: 'string', enum: ['no-store']),
                        ),
                    ],
                    content: new OA\JsonContent(ref: new Model(type: GroupPaymentStatusOutputDTO::class, name: 'GroupPaymentStatusResponse')),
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
                    description: 'Группа недоступна автору, неизвестна или имеет некорректный ID: `registration_group_not_found`',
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
