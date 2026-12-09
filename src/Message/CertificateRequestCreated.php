<?php

declare(strict_types=1);

namespace App\Message;

use App\Entity\CertificateRequest;

/**
 * Published to RabbitMQ when a certificate request is created.
 */
final readonly class CertificateRequestCreated
{
    /**
     * @param list<string> $sans
     */
    public function __construct(
        public int $requestId,
        public string $domain,
        public array $sans,
        public string $acmeEmail,
        public string $keyType,
        public ?int $organizationId,
        public ?int $organizationProviderId,
        public string $createdAt,
    ) {
    }

    public static function fromEntity(CertificateRequest $request): self
    {
        return new self(
            requestId: (int) $request->getId(),
            domain: $request->getDomain(),
            sans: $request->getSans(),
            acmeEmail: $request->getAcmeEmail(),
            keyType: $request->getKeyType(),
            organizationId: $request->getOrganization()?->getId(),
            organizationProviderId: $request->getOrganizationProvider()?->getId(),
            createdAt: $request->getCreatedAt()->format(\DateTimeInterface::ATOM),
        );
    }
}
