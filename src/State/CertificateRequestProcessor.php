<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\CertificateRequest;
use App\Message\CertificateRequestCreated;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Publishes the created certificate request to RabbitMQ (Messenger transport).
 *
 * @implements ProcessorInterface<CertificateRequest, CertificateRequest>
 */
final class CertificateRequestProcessor implements ProcessorInterface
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

        if ($data instanceof CertificateRequest && null !== $data->getId()) {
            $this->messageBus->dispatch(CertificateRequestCreated::fromEntity($data));
        }

        return $result;
    }
}
