<?php

declare(strict_types=1);

namespace App\Identity;

final class EmailAddress
{
    public static function normalize(string $email): string
    {
        return strtolower(trim($email));
    }
}
