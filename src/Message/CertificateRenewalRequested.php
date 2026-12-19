<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Published to the `acme_certificates_to_renew` RabbitMQ queue when the
 * renewal of the latest certificate of a request is requested from the
 * UI. The Celery worker runs `lego run --renew-force` for the request
 * and appends the freshly issued certificate as a new row (previous
 * certificates are kept). `requestedAt` (dispatch time) lets the
 * worker recognize a replayed message whose renewal already happened.
 */
final readonly class CertificateRenewalRequested
{
    public function __construct(
        public int $requestId,
        public string $requestedAt,
    ) {
    }
}
