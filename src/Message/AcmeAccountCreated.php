<?php

declare(strict_types=1);

namespace App\Message;

use App\Entity\AcmeAccount;

/**
 * Published to the `acme_accounts` RabbitMQ queue when an ACME account is created.
 *
 * A Celery job will consume it (later) to run the account registration
 * (`lego accounts register`) for the account identified by this ID.
 */
final readonly class AcmeAccountCreated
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
