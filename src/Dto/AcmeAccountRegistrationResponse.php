<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\AcmeAccount;
use LogicException;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Response body of POST /api/acme_accounts.
 *
 * Nothing is persisted at submission time (the form data is queued for the
 * Python consumer), so there is no database id yet: this DTO mirrors the
 * persisted-account representation with `id: null`. Returning a plain DTO
 * (instead of the transient entity) also avoids ApiPlatform trying to
 * generate an item IRI for an entity without an identifier.
 */
final readonly class AcmeAccountRegistrationResponse
{
    public function __construct(
        #[Groups(['acme_account:read'])]
        public ?int $id,
        #[Groups(['acme_account:read'])]
        public string $email,
        #[Groups(['acme_account:read'])]
        public string $organization,
        #[Groups(['acme_account:read'])]
        public string $server,
        #[Groups(['acme_account:read'])]
        public string $keyType,
        #[Groups(['acme_account:read'])]
        public bool $acceptTos,
        #[Groups(['acme_account:read'])]
        public string $status,
        #[Groups(['acme_account:read'])]
        public string $createdAt,
        #[Groups(['acme_account:read'])]
        public ?string $updatedAt,
        #[Groups(['acme_account:read'])]
        public ?string $eabKid,
    ) {
    }

    public static function fromEntity(AcmeAccount $account): self
    {
        $organizationId = $account->getOrganization()?->getId();
        $serverId = $account->getServer()?->getId();
        $keyTypeId = $account->getKeyType()?->getId();

        if (null === $organizationId || null === $serverId || null === $keyTypeId) {
            throw new LogicException('An ACME account registration requires an organization, a server and a key type.');
        }

        return new self(
            id: $account->getId(),
            email: $account->getEmail(),
            organization: '/api/organizations/'.$organizationId,
            server: '/api/acme_servers/'.$serverId,
            keyType: '/api/acme_key_types/'.$keyTypeId,
            acceptTos: $account->isAcceptTos(),
            status: $account->getStatus(),
            createdAt: $account->getCreatedAt()->format(\DATE_ATOM),
            updatedAt: $account->getUpdatedAt()?->format(\DATE_ATOM),
            eabKid: $account->getEabKid(),
        );
    }
}
