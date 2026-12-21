<?php

declare(strict_types=1);

namespace App\Message;

use App\Entity\AcmeAccount;
use LogicException;

/**
 * Published to the `acme_accounts` RabbitMQ queue when the account creation
 * form is submitted.
 *
 * Unlike the former payload (the persisted account's ID), this message
 * carries the form data itself, by numeric IDs: nothing is written to the
 * `acme_accounts` table at submission time. The Python consumer
 * (`celery/consume_acme_accounts.py`, run from the Celery container) inserts
 * the row after processing the message, then acknowledges it.
 */
final readonly class AcmeAccountRegistrationRequested
{
    public function __construct(
        public int $organizationId,
        public int $keyTypeId,
        public int $serverId,
        public string $email,
        public bool $acceptTos,
        public ?string $eabKid = null,
        public ?string $eabHmac = null,
    ) {
    }

    public static function fromEntity(AcmeAccount $account): self
    {
        $organizationId = $account->getOrganization()?->getId();
        $keyTypeId = $account->getKeyType()?->getId();
        $serverId = $account->getServer()?->getId();

        if (null === $organizationId || null === $keyTypeId || null === $serverId || '' === $account->getEmail()) {
            throw new LogicException('An ACME account registration requires an organization, a key type, a server and an email.');
        }

        $eabKid = $account->getEabKid();
        $eabHmac = $account->getEabHmac();
        if ((null === $eabKid || '' === trim($eabKid)) !== (null === $eabHmac || '' === trim($eabHmac))) {
            throw new LogicException('An ACME account registration with EAB requires both an EAB key identifier and an EAB HMAC key.');
        }

        return new self(
            organizationId: $organizationId,
            keyTypeId: $keyTypeId,
            serverId: $serverId,
            email: $account->getEmail(),
            acceptTos: $account->isAcceptTos(),
            eabKid: $eabKid,
            eabHmac: $eabHmac,
        );
    }
}
