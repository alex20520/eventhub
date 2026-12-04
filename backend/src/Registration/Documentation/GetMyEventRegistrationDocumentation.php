<?php

declare(strict_types=1);

namespace App\Registration\Documentation;

use App\Registration\DTO\Output\MyRegistrationGroupResponseOutputDTO;
use App\Registration\DTO\Output\MyRegistrationResponseOutputDTO;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class GetMyEventRegistrationDocumentation extends OA\Get
{
    public function __construct()
    {
        parent::__construct(
            path: '/api/v1/{locale}/me/event-registrations/{groupId}',
            operationId: 'getMyEventRegistration',
            summary: 'Получить доступную проекцию записи по группе',
            description: 'Автор получает полную группу в оболочке group; если единственное место принадлежит ему по подтверждённому email, возвращается компактная оболочка registration с личными данными и авторской оплатой. Приглашённый по подтверждённому email получает только своё место в оболочке registration: личные сведения, доли платежей и возвратов и действия своего места без состава, общих сумм и действий автора. При повторном участии выбирается действующее место, затем самое новое по created_at и ID; отменённые и истёкшие места сохраняют личный доступ. Роли не расширяют доступ. Чужой, неизвестный и неверный ID дают одинаковый 404 registration_group_not_found. Приватный API полной группы сохраняет прежний контракт.',
            tags: ['Registrations'],
            security: [['bearerAuth' => []]],
            parameters: [
                new OA\PathParameter(name: 'locale', required: true, schema: new OA\Schema(type: 'string', enum: ['ru', 'en'])),
                new OA\PathParameter(name: 'groupId', required: true, schema: new OA\Schema(type: 'string')),
            ],
            responses: [
                new OA\Response(response: 200, description: 'Только разрешённая проекция текущего пользователя', content: new OA\JsonContent(oneOf: [
                    new OA\Schema(ref: new Model(type: MyRegistrationGroupResponseOutputDTO::class, name: 'MyRegistrationGroupResponse')),
                    new OA\Schema(ref: new Model(type: MyRegistrationResponseOutputDTO::class, name: 'MyRegistrationResponse')),
                ])),
                new OA\Response(response: 401, description: 'Требуется действующая Bearer-сессия: unauthorized', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
                new OA\Response(response: 404, description: 'Группа не найдена или недоступна: registration_group_not_found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            ],
        );
    }
}
