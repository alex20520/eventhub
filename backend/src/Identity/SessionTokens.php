<?php

declare(strict_types=1);

namespace App\Identity;

use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

final readonly class SessionTokens implements AccessTokenHandlerInterface
{
    public function __construct(private Connection $db) {}

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        $row = $this->db->fetchAssociative('SELECT u.id, u.normalized_email, u.roles, s.id AS session_id, s.expires_at FROM identity_session s JOIN identity_user u ON u.id = s.user_id WHERE token_hash = ? AND revoked_at IS NULL AND expires_at > clock_timestamp()', [hash('sha256', $accessToken)]);
        if (!$row) {
            throw new BadCredentialsException();
        }
        return new UserBadge($row['id'], static fn () => new Participant($row['id'], $row['normalized_email'], json_decode($row['roles'], true, flags: JSON_THROW_ON_ERROR), $row['session_id'], (new \DateTimeImmutable($row['expires_at']))->format(DATE_ATOM)));
    }

    public function revoke(Participant $user): void
    {
        $this->db->executeStatement('UPDATE identity_session SET revoked_at = now() WHERE id = ?', [$user->sessionId]);
    }
}
