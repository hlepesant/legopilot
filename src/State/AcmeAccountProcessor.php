<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\AcmeAccount;
use App\Message\AcmeAccountCreated;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Persists the ACME account, then publishes its ID to the `acme_accounts`
 * RabbitMQ queue (Messenger transport) for the future Celery consumer.
 *
 * @implements ProcessorInterface<AcmeAccount, AcmeAccount>
 */
final class AcmeAccountProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private readonly ProcessorInterface $persistProcessor,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $result = $this->persistProcessor->process($data, $operation, $uriVariables, $context);

        if ($data instanceof AcmeAccount && null !== $data->getId()) {
            $this->messageBus->dispatch(AcmeAccountCreated::fromEntity($data));
        }

        return $result;
    }
}
