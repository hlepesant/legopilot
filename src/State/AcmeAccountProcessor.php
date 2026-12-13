<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Dto\AcmeAccountRegistrationResponse;
use App\Entity\AcmeAccount;
use App\Message\AcmeAccountRegistrationRequested;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Publishes the submitted account form data to the `acme_accounts` RabbitMQ
 * queue (Messenger transport) WITHOUT persisting anything: the
 * `acme_accounts` row is inserted later by the Python consumer
 * (`celery/consume_acme_accounts.py`), which acknowledges the message once
 * the account has been processed.
 *
 * Validation still happens on the entity before this processor runs, so an
 * invalid form is rejected (422) and nothing is published. The response is
 * a DTO mirroring the account representation with a null id (see
 * {@see AcmeAccountRegistrationResponse}).
 *
 * @implements ProcessorInterface<AcmeAccount, AcmeAccountRegistrationResponse>
 */
final class AcmeAccountProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof AcmeAccount) {
            $this->messageBus->dispatch(AcmeAccountRegistrationRequested::fromEntity($data));

            return AcmeAccountRegistrationResponse::fromEntity($data);
        }

        return $data;
    }
}
