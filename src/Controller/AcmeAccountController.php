<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use App\Queue\PendingAcmeAccountReader;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final class AcmeAccountController extends AbstractController
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly PendingAcmeAccountReader $pendingAcmeAccounts,
    ) {
    }

    /**
     * Account registration requests still waiting in the RabbitMQ
     * `acme_accounts` queue (peeked without consuming), shaped like
     * persisted accounts for display alongside the table contents.
     */
    public function pending(): JsonResponse
    {
        return $this->json($this->pendingAcmeAccounts->read());
    }

    public function used(Request $request): JsonResponse
    {
        $id = (int) $request->attributes->get('id');
        $connection = $this->registry->getManager()->getConnection();
        $usedRows = $connection->fetchAllAssociative(
            'SELECT DISTINCT account_id FROM acme_certificate_requests WHERE account_id = :account_id ORDER BY account_id',
            ['account_id' => $id],
        );

        return $this->json(['used' => [] !== $usedRows]);
    }
}
