<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\ApiKeyCertificateRequest;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Populates the denormalized `organization_id` column from the API
 * key's organization before persisting the link (the column is part of
 * both composite foreign keys in the database schema). The matching
 * organization of the certificate request is cross-checked by the
 * entity validation callback.
 *
 * @implements ProcessorInterface<ApiKeyCertificateRequest, ApiKeyCertificateRequest>
 */
final class ApiKeyCertificateRequestProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private readonly ProcessorInterface $persistProcessor,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof ApiKeyCertificateRequest) {
            $organizationId = $data->getApiKey()?->getOrganization()?->getId();
            if (null !== $organizationId) {
                $data->setOrganizationId($organizationId);
            }
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }
}
