<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\OrganizationProvider;
use App\Entity\OrganizationProviderParameter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Deletes an organization provider configuration: its parameter values
 * (organization_acme_provider_parameters rows) are deleted first, then the
 * configuration itself.
 *
 * @implements ProcessorInterface<OrganizationProvider, OrganizationProvider>
 */
final class OrganizationProviderDeleteProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.remove_processor')]
        private readonly ProcessorInterface $removeProcessor,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof OrganizationProvider && null !== $data->getId()) {
            $this->entityManager->createQueryBuilder()
                ->delete(OrganizationProviderParameter::class, 'parameter')
                ->where('parameter.organizationProvider = :organizationProvider')
                ->setParameter('organizationProvider', $data)
                ->getQuery()
                ->execute();
        }

        return $this->removeProcessor->process($data, $operation, $uriVariables, $context);
    }
}
