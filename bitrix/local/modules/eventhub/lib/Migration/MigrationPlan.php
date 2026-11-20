<?php

declare(strict_types=1);

namespace EventHub\Migration;

final class MigrationPlan
{
    /** Validate the complete file set before any migration can execute. */
    public static function build(array $applied, array $files): array
    {
        sort($files, SORT_STRING);
        $plan = [];
        foreach ($files as $file) {
            $version = basename($file, '.php');
            if (!preg_match('/^Version\d{14}$/', $version)) {
                throw new \RuntimeException('Invalid migration filename: '.$version);
            }
            $checksum = hash_file('sha256', $file);
            if ($checksum === false) {
                throw new \RuntimeException('Cannot read migration: '.$version);
            }
            if (isset($applied[$version]) && !hash_equals($applied[$version], $checksum)) {
                throw new \RuntimeException('Applied migration was modified: '.$version);
            }
            $plan[$version] = ['path' => $file, 'checksum' => $checksum];
        }
        foreach ($applied as $version => $checksum) {
            if (!isset($plan[$version])) {
                throw new \RuntimeException('Applied migration is missing: '.$version);
            }
        }
        return $plan;
    }
}
