<?php

declare(strict_types=1);

namespace App\Controller;

use App\Identity\{AuthenticationFailure, EmailAddress, LoginCodes, Participant, SessionTokens};
use App\Identity\Documentation;
use Symfony\Component\HttpFoundation\{Request, JsonResponse, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/v1/auth', format: 'json')]
#[\Symfony\Component\HttpKernel\Attribute\AsController]
final class IdentityController
{
    #[Route('/email-codes', name: 'requestEmailCode', methods: ['POST'])]
    #[Documentation\RequestEmailCodeDocumentation]
    public function requestCode(Request $request, LoginCodes $codes): Response
    {
        $body = json_decode($request->getContent(), true);
        if (!is_array($body) || array_diff_key($body, ['email' => true])) {
            return AuthenticationFailure::error('invalid_email', 'Укажите корректный email.', 422);
        }
        $email = $this->email($body);
        if (null === $email) {
            return AuthenticationFailure::error('invalid_email', 'Укажите корректный email.', 422);
        }
        return $codes->request($email) ? new Response(null, 202) : AuthenticationFailure::error('rate_limited', 'Повторите запрос позднее.', 429);
    }

    #[Route('/sessions', name: 'createSession', methods: ['POST'])]
    #[Documentation\CreateSessionDocumentation]
    public function create(Request $request, LoginCodes $codes): Response
    {
        $body = json_decode($request->getContent(), true);
        if (!is_array($body) || array_diff_key($body, ['email' => true, 'code' => true])) {
            return AuthenticationFailure::error('invalid_input', 'Укажите email и шестизначный код.', 422);
        }
        $email = $this->email($body);
        $code = $body['code'] ?? null;
        if (null === $email || !is_string($code) || !preg_match('/^[0-9]{6}$/D', $code)) {
            return AuthenticationFailure::error('invalid_input', 'Укажите email и шестизначный код.', 422);
        }
        $session = $codes->verify($email, $code);
        return $session ? new JsonResponse($session, 201, ['Cache-Control' => 'no-store']) : AuthenticationFailure::error('invalid_code', 'Код недействителен.', 401);
    }

    #[Route('/session', name: 'getSession', methods: ['GET'])]
    #[Documentation\GetSessionDocumentation]
    public function current(#[CurrentUser] ?Participant $user): Response
    {
        if (!$user) {
            return AuthenticationFailure::error('unauthorized', 'Требуется действующая сессия.', 401);
        }
        return new JsonResponse(['user' => ['id' => $user->id, 'email' => $user->email, 'roles' => $user->getRoles()], 'expiresAt' => $user->expiresAt], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/session', name: 'revokeSession', methods: ['DELETE'])]
    #[Documentation\RevokeSessionDocumentation]
    public function revoke(#[CurrentUser] ?Participant $user, SessionTokens $tokens): Response
    {
        if (!$user) {
            return AuthenticationFailure::error('unauthorized', 'Требуется действующая сессия.', 401);
        }
        $tokens->revoke($user);
        return new Response(null, 204);
    }

    private function email(mixed $body): ?string
    {
        $value = $body['email'] ?? null;
        $email = is_string($value) ? EmailAddress::normalize($value) : '';
        return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }
}
