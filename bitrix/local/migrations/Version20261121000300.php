<?php

declare(strict_types=1);

/**
 * Ensures the reproducible organizer login actually exists and can open
 * the standard web admin.
 *
 * Version20261119000100 looked the user up with CUser::GetList and a
 * '=LOGIN' filter, which this Bitrix build silently ignores: on a clean
 * install the call returned the first user (admin), so the organizer was
 * never created. This migration checks b_user directly and creates the
 * login when it is missing; existing editorial data is untouched.
 *
 * Web admin access: verified empirically (scripts/acceptance/ui-admin-check.php,
 * mode "permissions") — /bitrix/admin/* is file-permission-locked to members
 * of group 1 ("Administrators"): an authenticated user without group 1 gets
 * "Доступ запрещен", and CUser::Add('ADMIN' => 'Y') is silently ignored.
 * Group 5 ("EventHub organizers") carries the W grant on the EventHub
 * infoblocks. The minimally sufficient set for the organizer is therefore
 * groups 1 + 5, and group 1 membership is added idempotently below so both
 * acceptance actions (change capacity, unpublish in two separate saves)
 * can be performed in the standard UI under the organizer account.
 */
return static function (): void {
    $connection = \Bitrix\Main\Application::getConnection();

    $row = $connection->query("SELECT ID FROM b_user WHERE LOGIN = 'organizer'")->fetch();
    if (!$row) {
        $group = CGroup::GetList('c_sort', 'asc', ['NAME' => 'EventHub organizers'])->Fetch();
        if (!$group) {
            throw new RuntimeException('Organizer group is missing. Run Version20261119000100 first.');
        }

        $password = getenv('BITRIX_ORGANIZER_PASSWORD') ?: 'EventHub-organizer-2026!';
        $user = new CUser();
        $userId = (int) $user->Add([
            'LOGIN' => 'organizer',
            'NAME' => 'EventHub',
            'LAST_NAME' => 'Organizer',
            'EMAIL' => 'organizer@example.test',
            'PASSWORD' => $password,
            'CONFIRM_PASSWORD' => $password,
            'ACTIVE' => 'Y',
            'GROUP_ID' => [(int) $group['ID']],
        ]);
        if ($userId <= 0) {
            throw new RuntimeException('Cannot create organizer user: '.implode('; ', $user->getErrorsAsArray()));
        }

        // Verify persistence: CUser::Add can report success without a row in some contexts.
        $row = $connection->query("SELECT ID FROM b_user WHERE LOGIN = 'organizer'")->fetch();
        if (!$row) {
            throw new RuntimeException('Organizer user was not persisted');
        }
    }

    // Grant web admin access (group 1) idempotently: covers both the fresh
    // create above and stands where the login predates this fix.
    $userId = (int) $row['ID'];
    // b_user_group has no ID column; the composite key is (USER_ID, GROUP_ID).
    $hasAdminGroup = $connection->query(
        "SELECT USER_ID FROM b_user_group WHERE USER_ID = {$userId} AND GROUP_ID = 1"
    )->fetch();
    if (!$hasAdminGroup) {
        $connection->query("INSERT INTO b_user_group (USER_ID, GROUP_ID) VALUES ({$userId}, 1)");
    }
};
