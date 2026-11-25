<?php

declare(strict_types=1);

namespace App\Registration;

use App\Registration\Exception\RegistrationRejected;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final readonly class RegistrationThrottle
{
    public function __construct(
        #[Target('limiter.registrations_author')]
        private RateLimiterFactoryInterface $byAuthor,
        #[Target('limiter.registrations_source')]
        private RateLimiterFactoryInterface $bySource,
    ) {
    }

    public function assertAllowed(string $authorId, string $source): void
    {
        // Count rejected attempts in both buckets, even when one limit is exhausted.
        $author = $this->byAuthor->create($authorId)->consume();
        $sourceLimit = $this->bySource->create($source)->consume();

        if (!$author->isAccepted() || !$sourceLimit->isAccepted()) {
            $retryAfter = max($author->getRetryAfter()->getTimestamp(), $sourceLimit->getRetryAfter()->getTimestamp()) - time();

            throw RegistrationRejected::rateLimited(max(1, $retryAfter));
        }
    }
}
