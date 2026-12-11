<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Provider;
use App\Entity\ProviderParameter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Deletes a provider's parameters first (every `acme_provider_parameters`
 * record referencing it), then deletes the provider itself.
 *
 * @implements ProcessorInterface<Provider, Provider>
 */
final class ProviderDeleteProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.remove_processor')]
        private readonly ProcessorInterface $removeProcessor,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof Provider && null !== $data->getId()) {
            $this->entityManager->createQueryBuilder()
                ->delete(ProviderParameter::class, 'parameter')
                ->where('parameter.provider = :provider')
                ->setParameter('provider', $data)
                ->getQuery()
                ->execute();
        }

        return $this->removeProcessor->process($data, $operation, $uriVariables, $context);
    }
}
