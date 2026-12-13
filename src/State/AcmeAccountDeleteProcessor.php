<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\AcmeAccount;
use App\Message\AcmeAccountToDelete;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Deletes an ACME account: first publishes a deletion request (email +
 * directory_api snapshot) to the `acme_accounts_to_delete` queue, whose
 * dedicated Python consumer (`celery/delete_acme_account.py`, running in
 * the Celery container that can access the lego storage) removes the
 * account files; then deletes the database row.
 *
 * The PHP container has no access to the lego files, hence the queue
 * hand-off. If publishing fails, the row is kept so the deletion can be
 * retried; the consumer tolerates already-deleted files, so a duplicated
 * queue message is harmless.
 *
 * @implements ProcessorInterface<AcmeAccount, AcmeAccount>
 */
final class AcmeAccountDeleteProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.remove_processor')]
        private readonly ProcessorInterface $removeProcessor,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof AcmeAccount && null !== $data->getId()) {
            $this->messageBus->dispatch(AcmeAccountToDelete::fromEntity($data));
        }

        return $this->removeProcessor->process($data, $operation, $uriVariables, $context);
    }
}
