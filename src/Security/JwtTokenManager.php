<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Creates and verifies HS256 JSON Web Tokens.
 */
final class JwtTokenManager
{
    private const ALGORITHM = 'HS256';

    public function __construct(
        #[Autowire('%env(APP_JWT_SECRET)%')]
        private readonly string $secret,
        #[Autowire('%env(int:APP_JWT_TTL)%')]
        private readonly int $ttl = 3600,
    ) {
    }

    public function create(User $user): string
    {
        $now = time();

        return JWT::encode([
            'sub' => $user->getId(),
            'email' => $user->getEmail(),
            'iat' => $now,
            'exp' => $now + $this->ttl,
        ], $this->secret, self::ALGORITHM);
    }

    /**
     * @throws \UnexpectedValueException|\Firebase\JWT\ExpiredException|\Firebase\JWT\SignatureInvalidException
     */
    public function decode(string $token): object
    {
        return JWT::decode($token, new Key($this->secret, self::ALGORITHM));
    }
}
