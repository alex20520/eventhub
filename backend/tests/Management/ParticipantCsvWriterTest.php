<?php

declare(strict_types=1);

namespace App\Tests\Management;

use App\Management\ParticipantCsvWriter;
use PHPUnit\Framework\TestCase;

final class ParticipantCsvWriterTest extends TestCase
{
    public function testRejectsPartialWrite(): void
    {
        stream_wrapper_register('partialcsv', LimitedCsvStream::class);
        $stream = fopen('partialcsv://output', 'wb');
        try {
            $this->expectExceptionMessage('csv_write_failed');
            ParticipantCsvWriter::write($stream, ['a@example.test', 'Участник', '02.01.2026 09:00', 'confirmed']);
        } finally {
            fclose($stream);
            stream_wrapper_unregister('partialcsv');
        }
    }
}

final class LimitedCsvStream
{
    public $context;
    private int $remaining = 3;

    public function stream_open($path, $mode, $options, &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $bytes): int
    {
        $written = min(strlen($bytes), $this->remaining);
        $this->remaining -= $written;
        return $written;
    }
}
