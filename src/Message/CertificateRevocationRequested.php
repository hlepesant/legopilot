<?php

declare(strict_types=1);

namespace App\Message;

use App\Entity\Certificate;

/**
 * Published to the `acme_certificates_to_revoke` RabbitMQ queue when the
 * revocation of a certificate is requested from the UI. The Celery
 * worker runs `lego certificates revoke` for the certificate (its
 * account, server and stored files are needed, which only the worker
 * can access) and only then updates the row's status to `revoked`.
 */
final readonly class CertificateRevocationRequested
{
    public function __construct(
        public int $certificateId,
    ) {
    }

    public static function fromEntity(Certificate $certificate): self
    {
        return new self(
            certificateId: (int) $certificate->getId(),
        );
    }
}
