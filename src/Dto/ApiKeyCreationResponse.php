<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\ApiKey;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Response body of POST /api/api_keys.
 *
 * The plain token (`token`) is only present here, once, at creation
 * time: only its SHA-256 hash is stored and it is never returned again.
 */
final readonly class ApiKeyCreationResponse
{
    public function __construct(
        #[Groups(['api_key:creation:read'])]
        public ?int $id,
        #[Groups(['api_key:creation:read'])]
        public string $organization,
        #[Groups(['api_key:creation:read'])]
        public ?string $createdBy,
        #[Groups(['api_key:creation:read'])]
        public string $name,
        #[Groups(['api_key:creation:read'])]
        public string $status,
        #[Groups(['api_key:creation:read'])]
        public ?string $expiresAt,
        #[Groups(['api_key:creation:read'])]
        public ?string $lastUsedAt,
        #[Groups(['api_key:creation:read'])]
        public int $counter,
        #[Groups(['api_key:creation:read'])]
        public string $createdAt,
        #[Groups(['api_key:creation:read'])]
        public ?string $updatedAt,
        #[Groups(['api_key:creation:read'])]
        public string $token,
    ) {
    }

    public static function fromEntity(ApiKey $apiKey, string $token): self
    {
        return new self(
            id: $apiKey->getId(),
            organization: '/api/organizations/'.$apiKey->getOrganization()?->getId(),
            createdBy: null !== $apiKey->getCreatedBy()?->getId()
                ? '/api/users/'.$apiKey->getCreatedBy()->getId()
                : null,
            name: $apiKey->getName(),
            status: $apiKey->getStatus(),
            expiresAt: $apiKey->getExpiresAt()?->format(\DateTimeInterface::ATOM),
            lastUsedAt: $apiKey->getLastUsedAt()?->format(\DateTimeInterface::ATOM),
            counter: $apiKey->getCounter(),
            createdAt: $apiKey->getCreatedAt()->format(\DateTimeInterface::ATOM),
            updatedAt: $apiKey->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
            token: $token,
        );
    }
}
