<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class AuthController extends AbstractController
{
    /**
     * Never executed: the json_login firewall authenticates POST /api/login
     * and JwtLoginSuccessHandler returns the token.
     */
    #[Route('/api/login', name: 'app_login', methods: ['POST'])]
    public function login(): never
    {
        throw new \LogicException('This route is handled by the security firewall.');
    }

    #[Route('/api/me', name: 'app_me', methods: ['GET'])]
    public function me(#[CurrentUser] ?User $user): JsonResponse
    {
        if (null === $user) {
            return new JsonResponse(['error' => 'unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        return new JsonResponse([
            'id' => $user->getId(),
            'username' => $user->getUsername(),
            'email' => $user->getEmail(),
            'role' => $user->getRole(),
            'organization' => $user->getOrganization()?->getId(),
        ]);
    }
}
