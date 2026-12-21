<?php

declare(strict_types=1);

namespace App\Message;

use App\Entity\AcmeAccount;

/**
 * Published to the `acme_accounts_to_recover` RabbitMQ queue when the
 * recovery of an unregistered ACME account is requested. The Python
 * worker restores the account private key into the lego storage from
 * the database content, runs `lego accounts recover` with it, then
 * stores the refreshed account data and flips the status back to
 * `ready` — or back to `unregistered` on failure.
 */
final readonly class AcmeAccountRecoveryRequested
{
    public function __construct(
        public int $accountId,
    ) {
    }

    public static function fromEntity(AcmeAccount $account): self
    {
        return new self(
            accountId: (int) $account->getId(),
        );
    }
}
