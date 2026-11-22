<?php

declare(strict_types=1);

namespace App\Identity;

use Symfony\Component\Security\Core\User\UserInterface;

#[\Symfony\Component\DependencyInjection\Attribute\Exclude]
final readonly class Participant implements UserInterface
{
    public function __construct(public string $id, public string $email, private array $roles, public string $sessionId, public string $expiresAt) {}
    public function getUserIdentifier(): string { return $this->id; }
    public function getRoles(): array { return array_values(array_unique(['ROLE_PARTICIPANT', ...$this->roles])); }
}
