<?php

declare(strict_types=1);

/**
 * Demo organizer access without the global administrators group.
 *
 * The web admin gate is the file permission task of the admin folder, not a
 * group flag. The check sits in the main prolog
 * (bitrix/modules/main/include.php, prolog_before):
 *
 *   $USER->CanDoFileOperation('fm_view_file', [SITE_ID, $scriptFile])
 *     or GetMessage('ACCESS_DENIED').' '.GetMessage('ACCESS_DENIED_FILE', ['#FILE#' => $scriptFile])
 *
 * CanDoFileOperation() delegates to CMain::GetFileAccessPermission()
 * (bitrix/modules/main/classes/general/main.php), which walks the .access.php
 * files from the script up to the document root. The distribution ships
 * /bitrix/.access.php with `$PERM["admin"]["*"]="D"`, i.e. every group is
 * denied the admin folder, and only group 1 bypasses that walk through the
 * hardcoded $bAdminM branch inside GetFileAccessPermission(). That branch is
 * why Version20261121000300 added the organizer to group 1.
 *
 * A per-group entry is the supported way out: a group granted the main "file"
 * task R on /bitrix/admin gets fm_view_file/fm_view_listing, so the admin
 * scripts load, while the editorial actions remain governed by the infoblock
 * rights (group 5 keeps W on the three EventHub infoblocks). Group 5 therefore
 * needs no administrators membership.
 *
 * This migration grants group 5 file task R on /bitrix/admin, keeps every
 * other .access.php entry as it is, and revokes the organizers' group 1
 * membership. No other user or group is touched.
 */
return static function (): void {
    $application = $GLOBALS['APPLICATION'] ?? null;
    if (!$application instanceof CMain) {
        throw new RuntimeException('CMain is not initialised');
    }

    $connection = \Bitrix\Main\Application::getConnection();

    $group = CGroup::GetList('c_sort', 'asc', ['NAME' => 'EventHub organizers'])->Fetch();
    if (!$group) {
        throw new RuntimeException('Organizer group is missing. Run Version20261119000100 first.');
    }
    $groupId = (int) $group['ID'];

    $adminFolder = '/bitrix/admin';
    $accessFile = rtrim((string) $_SERVER['DOCUMENT_ROOT'], '/').'/bitrix/.access.php';
    $permissions = [];
    if (is_file($accessFile)) {
        $PERM = [];
        include $accessFile;
        if (isset($PERM['admin']) && is_array($PERM['admin'])) {
            $permissions = $PERM['admin'];
        }
    }
    // Keep the "any group" fallback exactly as the distribution defines it and
    // add (or repair) the organizer entry only.
    $permissions['*'] = $permissions['*'] ?? 'D';
    $permissions[(string) $groupId] = 'R';

    if ((string) $application->GetFileAccessPermission($adminFolder, [$groupId]) !== 'R') {
        $application->SetFileAccessPermission($adminFolder, $permissions, true);
    }

    // Verify by reading the permission back through the same code path the
    // prolog uses, so a silently ignored write cannot pass as success.
    $actual = (string) $application->GetFileAccessPermission($adminFolder, [$groupId]);
    if ($actual !== 'R') {
        throw new RuntimeException(
            'Cannot grant file task R on '.$adminFolder.' to group '.$groupId.', got "'.$actual.'"',
        );
    }

    $row = $connection->query("SELECT ID FROM b_user WHERE LOGIN = 'organizer'")->fetch();
    if (!$row) {
        return;
    }
    $userId = (int) $row['ID'];

    // The editorial group is what the UI scenario relies on; make sure the
    // login has it even on stands created before the group existed.
    $hasGroup = $connection->query(
        "SELECT USER_ID FROM b_user_group WHERE USER_ID = {$userId} AND GROUP_ID = {$groupId}",
    )->fetch();
    if (!$hasGroup) {
        $connection->query("INSERT INTO b_user_group (USER_ID, GROUP_ID) VALUES ({$userId}, {$groupId})");
    }

    // Revoke the administrators membership granted by Version20261121000300:
    // a demo content editor must not manage users, groups or settings.
    $connection->query("DELETE FROM b_user_group WHERE USER_ID = {$userId} AND GROUP_ID = 1");
    $stillAdmin = $connection->query(
        "SELECT COUNT(*) AS C FROM b_user_group WHERE USER_ID = {$userId} AND GROUP_ID = 1",
    )->fetch();
    if ((int) ($stillAdmin['C'] ?? 0) !== 0) {
        throw new RuntimeException('Organizer is still a member of group 1');
    }
};
