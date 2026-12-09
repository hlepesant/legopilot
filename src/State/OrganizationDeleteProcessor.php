<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Organization;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Soft delete: DELETE /api/organizations/{id} flags the organization as
 * deleted instead of removing the row (and its users).
 *
 * @implements ProcessorInterface<Organization, Organization>
 */
final class OrganizationDeleteProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private readonly ProcessorInterface $persistProcessor,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (!$data instanceof Organization) {
            return null;
        }

        $data->setStatus(Organization::STATUS_DELETED);

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }
}
