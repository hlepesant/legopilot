<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final class AcmeServerController extends AbstractController
{
    public function __construct(
        private readonly ManagerRegistry $registry,
    ) {
    }

    public function used(Request $request): JsonResponse
    {
        $id = (int) $request->attributes->get('id');
        $connection = $this->registry->getManager()->getConnection();
        $usedRows = $connection->fetchAllAssociative(
            'SELECT DISTINCT server_id FROM acme_accounts WHERE server_id = :server_id ORDER BY server_id',
            ['server_id' => $id],
        );

        return $this->json(['used' => [] !== $usedRows]);
    }
}
