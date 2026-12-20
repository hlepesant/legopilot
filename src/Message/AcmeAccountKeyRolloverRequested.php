<?php

declare(strict_types=1);

namespace App\Message;

use App\Entity\AcmeAccount;

/**
 * Published to the `acme_accounts_to_rollover` RabbitMQ queue when a
 * key rollover is requested for an ACME account. The Celery worker
 * runs `lego accounts keyrollover` (the account files and private key
 * only exist in its storage), then stores the new key material
 * (`account_key` / `account_json`) back into the database and flips
 * the status from `pending` to `ready` — or to `error` on failure.
 */
final readonly class AcmeAccountKeyRolloverRequested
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
