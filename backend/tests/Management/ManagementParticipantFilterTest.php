<?php

declare(strict_types=1);

namespace App\Tests\Management;

use App\Management\ParticipantStatusFilter;
use PHPUnit\Framework\TestCase;

final class ManagementParticipantFilterTest extends TestCase
{
    public function testDefaultAllAndCanonicalSelection(): void
    {
        self::assertSame(['confirmed'], ParticipantStatusFilter::parse());
        self::assertSame(['confirmed', 'pending_payment', 'expired', 'cancelled'], ParticipantStatusFilter::parse('all'));
        self::assertSame(['pending_payment', 'cancelled'], ParticipantStatusFilter::parse('cancelled,pending_payment,cancelled'));
    }

    public function testRejectsMalformedSelectionAsAWhole(): void
    {
        foreach ([['confirmed'], '', 'confirmed,', ',expired', 'unknown', 'confirmed,all', null] as $invalid) {
            self::assertNull(ParticipantStatusFilter::parse($invalid));
        }
    }
}
