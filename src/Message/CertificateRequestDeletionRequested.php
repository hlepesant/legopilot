<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Published to the `acme_certificate_requests_to_delete` RabbitMQ queue
 * when a certificate request that still has valid certificates is
 * deleted. The Celery worker first revokes every valid certificate at
 * the CA (`lego certificates revoke`) and only then deletes the
 * certificate rows and the request row. If a revocation fails, the
 * deletion is aborted and nothing is removed.
 */
final readonly class CertificateRequestDeletionRequested
{
    public function __construct(
        public int $requestId,
    ) {
    }
}
