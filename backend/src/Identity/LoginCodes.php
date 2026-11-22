<?php

declare(strict_types=1);

namespace App\Identity;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class LoginCodes
{
    public function __construct(
        private Connection $db,
        #[Autowire('%kernel.secret%')] private string $secret,
        #[Autowire('%env(int:CODE_TTL)%')] private int $ttl,
        #[Autowire('%env(int:CODE_RESEND_INTERVAL)%')] private int $interval,
        #[Autowire('%env(int:CODE_ATTEMPTS)%')] private int $attempts,
        #[Autowire('%env(int:SESSION_TTL)%')] private int $sessionTtl,
        #[Autowire('%env(int:DELIVERY_ATTEMPTS)%')] private int $deliveryAttempts,
    ) {}

    public function request(string $email): bool
    {
        return $this->db->transactional(function () use ($email): bool {
            $this->lockAddress($email);
            if ($this->db->fetchOne("SELECT 1 FROM email_verification_request WHERE normalized_email = ? AND created_at > clock_timestamp() - (? * interval '1 second') LIMIT 1", [$email, $this->interval])) {
                return false;
            }
            $this->db->executeStatement('UPDATE email_verification_request SET replaced_at = now() WHERE normalized_email = ? AND replaced_at IS NULL AND consumed_at IS NULL', [$email]);
            $id = $this->db->fetchOne('SELECT gen_random_uuid()');
            $code = sprintf('%06d', random_int(0, 999999));
            $expires = $this->db->fetchOne("INSERT INTO email_verification_request (id, normalized_email, code_hash, expires_at) VALUES (?, ?, ?, now() + (? * interval '1 second')) RETURNING expires_at", [$id, $email, $this->digest($id, $code), $this->ttl]);
            $this->db->executeStatement("INSERT INTO email_delivery (id, deduplication_key, recipient_email, template, payload, max_attempts, expires_at) VALUES (gen_random_uuid(), ?, ?, 'login_code', ?, ?, ?)", ['login:'.$id, $email, json_encode(['verification_id' => $id, 'code' => $code], JSON_THROW_ON_ERROR), $this->deliveryAttempts, $expires]);
            return true;
        });
    }

    public function verify(string $email, string $code): ?array
    {
        return $this->db->transactional(function () use ($email, $code): ?array {
            $this->lockAddress($email);
            $row = $this->db->fetchAssociative('SELECT id, code_hash FROM email_verification_request WHERE normalized_email = ? AND replaced_at IS NULL AND consumed_at IS NULL AND expires_at > clock_timestamp() AND attempts < ? FOR UPDATE', [$email, $this->attempts]);
            if (!$row) {
                return null;
            }
            if (!hash_equals($row['code_hash'], $this->digest($row['id'], $code))) {
                $this->db->executeStatement('UPDATE email_verification_request SET attempts = attempts + 1 WHERE id = ?', [$row['id']]);
                return null;
            }
            $this->db->executeStatement('UPDATE email_verification_request SET consumed_at = now() WHERE id = ?', [$row['id']]);
            $user = $this->db->fetchOne('INSERT INTO identity_user (id, normalized_email) VALUES (gen_random_uuid(), ?) ON CONFLICT (normalized_email) DO UPDATE SET normalized_email = excluded.normalized_email RETURNING id', [$email]);
            $token = bin2hex(random_bytes(32));
            $expires = $this->db->fetchOne("INSERT INTO identity_session (id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, now() + (? * interval '1 second')) RETURNING expires_at", [$user, hash('sha256', $token), $this->sessionTtl]);
            return ['token' => $token, 'expiresAt' => (new \DateTimeImmutable($expires))->format(DATE_ATOM)];
        });
    }

    private function lockAddress(string $email): void
    {
        $this->db->executeStatement('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$email]);
    }

    private function digest(string $id, string $code): string
    {
        return hash_hmac('sha256', $id.':'.$code, $this->secret);
    }
}
