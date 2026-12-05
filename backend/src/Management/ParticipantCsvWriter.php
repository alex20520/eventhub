<?php

declare(strict_types=1);

namespace App\Management;

final class ParticipantCsvWriter
{
    /** @param resource $output */
    public static function write($output, array $fields): void
    {
        $row = fopen('php://memory', 'w+b');
        try {
            $length = fputcsv($row, $fields, ';', '"', '', "\r\n");
            if (false === $length || !rewind($row)) {
                throw new \RuntimeException('csv_write_failed');
            }
            $bytes = stream_get_contents($row);
            if (false === $bytes || strlen($bytes) !== $length || fwrite($output, $bytes) !== $length) {
                throw new \RuntimeException('csv_write_failed');
            }
        } finally {
            fclose($row);
        }
    }
}
