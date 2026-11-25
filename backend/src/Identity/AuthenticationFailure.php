<?php

declare(strict_types=1);

namespace App\Identity;

use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};
use App\Error\ErrorResponse;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

final class AuthenticationFailure implements AuthenticationFailureHandlerInterface, AuthenticationEntryPointInterface
{
    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return self::error('unauthorized', 'Требуется действующая сессия.', 401);
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return self::error('unauthorized', 'Требуется действующая сессия.', 401);
    }

    public static function error(string $code, string $message, int $status): JsonResponse
    {
        $response = ErrorResponse::json($code, $message, [], $status);
        if (401 === $status) {
            $response->headers->set('WWW-Authenticate', 'Bearer');
        }
        return $response;
    }
}
