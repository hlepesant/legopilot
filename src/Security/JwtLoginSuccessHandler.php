<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;

/**
 * Returns the JWT once json_login has validated email + password.
 */
final class JwtLoginSuccessHandler implements AuthenticationSuccessHandlerInterface
{
    public function __construct(private readonly JwtTokenManager $jwtTokenManager)
    {
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token): ?Response
    {
        $user = $token->getUser();
        \assert($user instanceof User);

        return new JsonResponse([
            'token' => $this->jwtTokenManager->create($user),
        ]);
    }
}
