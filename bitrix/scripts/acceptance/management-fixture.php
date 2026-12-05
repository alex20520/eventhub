<?php

declare(strict_types=1);

require '/opt/eventhub/bootstrap.php';

$operation = $argv[1] ?? '';
$run = $argv[2] ?? '';
if (!preg_match('/\A[a-z0-9-]{1,48}\z/', $run)) {
    throw new InvalidArgumentException('Usage: management-fixture.php create|first|second RUN');
}
$block = CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch();
$blockId = (int) ($block['ID'] ?? 0);
$sort = 'c_sort';
$order = 'asc';
$group = CGroup::GetList($sort, $order, ['NAME' => 'EventHub organizers'])->Fetch();
if (0 === $blockId || !$group) {
    throw new RuntimeException('Run the EventHub CMS migrations first.');
}
$xmlId = 'management-acceptance-'.$run;
$existing = CIBlockElement::GetList([], ['IBLOCK_ID' => $blockId, '=XML_ID' => $xmlId], false, false, ['ID'])->Fetch();
$connection = \Bitrix\Main\Application::getConnection();
$organizers = [];
foreach (['first', 'second'] as $name) {
    $login = 'management-'.$run.'-'.$name;
    $user = $connection->query("SELECT ID FROM b_user WHERE LOGIN = '".$connection->getSqlHelper()->forSql($login)."'")->fetch();
    if (!$user && 'create' === $operation) {
        $password = bin2hex(random_bytes(24)).'aA1!';
        $cmsUser = new CUser();
        $id = $cmsUser->Add([
            'LOGIN' => $login, 'EMAIL' => $login.'@example.test', 'NAME' => 'Приёмка 5.1 '.$name,
            'ACTIVE' => 'Y', 'PASSWORD' => $password, 'CONFIRM_PASSWORD' => $password,
            'GROUP_ID' => [(int) $group['ID']],
        ]);
        if (!$id) {
            throw new RuntimeException($cmsUser->LAST_ERROR);
        }
        $user = ['ID' => $id];
    }
    if (!$user) {
        throw new RuntimeException('Run create first.');
    }
    $organizers[$name] = (string) $user['ID'];
}
if ('create' === $operation) {
    if ($existing) {
        throw new RuntimeException('Use a new RUN; existing fixtures are never overwritten by create.');
    }
    $enum = static function (string $code, string $value) use ($blockId): int {
        $property = CIBlockProperty::GetList([], ['IBLOCK_ID' => $blockId, 'CODE' => $code])->Fetch();
        $row = CIBlockPropertyEnum::GetList([], ['IBLOCK_PROPERTY_ID' => $property['ID'], 'XML_ID' => $value])->Fetch();
        return (int) $row['ID'];
    };
    $start = new DateTimeImmutable('+30 days', new DateTimeZone('Europe/Moscow'));
    $element = new CIBlockElement();
    $id = $element->Add([
        'IBLOCK_ID' => $blockId, 'XML_ID' => $xmlId, 'CODE' => $xmlId,
        'ACTIVE' => 'Y', 'NAME' => 'Приёмка управления 5.1 '.$run,
        'DETAIL_TEXT' => 'Отдельное тестовое событие для передачи назначения и отмены одного места.',
        'DETAIL_TEXT_TYPE' => 'text',
        'PROPERTY_VALUES' => [
            'STARTS_AT' => $start->format(DateTimeInterface::RFC3339),
            'ENDS_AT' => $start->modify('+2 hours')->format(DateTimeInterface::RFC3339),
            'TIMEZONE' => 'Europe/Moscow', 'CAPACITY' => 10,
            'FORMAT' => $enum('FORMAT', 'offline'), 'CITY_CODE' => $enum('CITY_CODE', 'moscow'),
            'TOPIC_CODE' => $enum('TOPIC_CODE', 'frontend'), 'ORGANIZER_ID' => (int) $organizers['first'],
        ],
    ]);
    if (!$id) {
        throw new RuntimeException(implode('; ', $element->getErrorsAsArray()));
    }
} elseif (in_array($operation, ['first', 'second'], true) && $existing) {
    $id = (int) $existing['ID'];
    CIBlockElement::SetPropertyValuesEx($id, $blockId, ['ORGANIZER_ID' => (int) $organizers[$operation]]);
} else {
    throw new InvalidArgumentException('Unknown operation or missing fixture.');
}
$snapshot = (new \EventHub\Content\EventRepository())->export((string) $id)[0];
echo json_encode([
    'eventId' => (string) $id, 'run' => $run, 'organizers' => $organizers,
    'assigned' => $snapshot['organizerId'], 'sourceVersion' => $snapshot['sourceVersion'],
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
