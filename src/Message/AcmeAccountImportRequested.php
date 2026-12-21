<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Published to the `acme_accounts_to_import` RabbitMQ queue when an
 * ACME account is imported from an existing private key (the import
 * form of the organization accounts page). The Python worker restores
 * the key into the lego storage, runs `lego accounts recover` with it,
 * then inserts the account row (`ready` on success, `error` on
 * failure) — mirroring account registration, nothing is persisted
 * here at submission time. The private key material transits through
 * the broker to the worker that owns the lego storage.
 */
final readonly class AcmeAccountImportRequested
{
    public function __construct(
        public int $organizationId,
        public int $keyTypeId,
        public int $serverId,
        public string $email,
        public string $privateKey,
    ) {
    }
}
