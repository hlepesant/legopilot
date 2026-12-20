<?php

declare(strict_types=1);

namespace App\Message;

use App\Entity\AcmeAccount;

/**
 * Published to the `acme_accounts_to_unregister` RabbitMQ queue when an
 * ACME account is deleted (DELETE operation).
 *
 * The PHP container cannot run lego nor access its storage, so the
 * actual unregistration is delegated to the Python worker
 * (`lego accounts unregister`, which deactivates the account at the CA
 * and archives its files): only on success does the worker delete the
 * database row; on failure it sets the account status to `error` and
 * keeps the row. The payload carries only the account id — the worker
 * loads the account (email, server, key type) from the database,
 * which still exists at this point.
 */
final readonly class AcmeAccountUnregistrationRequested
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
