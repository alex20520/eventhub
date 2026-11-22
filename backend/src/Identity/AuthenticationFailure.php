<?php

declare(strict_types=1);

namespace App\Identity;

use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;

final class AuthenticationFailure implements AuthenticationFailureHandlerInterface
{
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return self::error('unauthorized', 'Требуется действующая сессия.', 401);
    }

    public static function error(string $code, string $message, int $status): JsonResponse
    {
        $response = new JsonResponse(['error' => ['code' => $code, 'message' => $message, 'details' => (object) [], 'requestId' => 'EH-REQ-'.bin2hex(random_bytes(12))]], $status);
        if (401 === $status) {
            $response->headers->set('WWW-Authenticate', 'Bearer');
        }
        return $response;
    }
}
