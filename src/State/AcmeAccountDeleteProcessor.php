<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\AcmeAccount;
use App\Entity\CertificateRequest;
use App\Message\AcmeAccountUnregistrationRequested;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Deletes an ACME account in two steps: first publishes an
 * unregistration request (account id) to the
 * `acme_accounts_to_unregister` queue, whose Python worker runs
 * `lego accounts unregister` (deactivating the account at the CA and
 * archiving its files, which only the worker can access) and deletes
 * the database row only on success — setting the account status to
 * `error` and keeping the row on failure. The row is therefore still
 * present right after this processor runs.
 *
 * An account used by a certificate request cannot be deleted at all
 * (409): its certificates depend on it.
 *
 * @implements ProcessorInterface<AcmeAccount, AcmeAccount>
 */
final class AcmeAccountDeleteProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof AcmeAccount && null !== $data->getId()) {
            $manager = $this->registry->getManager();
            $used = $manager->getRepository(CertificateRequest::class)->count(['account' => $data]);
            if ($used > 0) {
                throw new ConflictHttpException('This ACME account is used by certificate requests and cannot be deleted.');
            }

            $this->messageBus->dispatch(AcmeAccountUnregistrationRequested::fromEntity($data));
        }

        return null;
    }
}
