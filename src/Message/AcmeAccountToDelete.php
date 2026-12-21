<?php

declare(strict_types=1);

namespace App\Message;

use App\Entity\AcmeAccount;

/**
 * Published to the `acme_accounts_to_delete` RabbitMQ queue when an
 * already-unregistered ACME account is permanently deleted (DELETE
 * operation).
 *
 * The PHP container cannot access the lego storage (the `lego_data`
 * volume is only mounted to the Celery containers), so the actual
 * file deletion is delegated to the Python worker
 * (`celery/account_deletion.py`), which removes `account.json` and
 * `<email>.key` from `<LEGO_PATH>/accounts/<directory_api>/<email>/`
 * and then deletes the database row. The payload snapshots everything
 * the consumer needs, and the row only disappears once the worker has
 * removed the files, so the deletion can simply be retried after a
 * failure.
 */
final readonly class AcmeAccountToDelete
{
    public function __construct(
        public ?int $accountId,
        public string $email,
        public ?int $serverId,
        public ?string $directoryApi,
    ) {
    }

    public static function fromEntity(AcmeAccount $account): self
    {
        return new self(
            accountId: $account->getId(),
            email: $account->getEmail(),
            serverId: $account->getServer()?->getId(),
            directoryApi: $account->getServer()?->getDirectoryApi(),
        );
    }
}
