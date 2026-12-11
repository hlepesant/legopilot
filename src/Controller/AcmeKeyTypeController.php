<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final class AcmeKeyTypeController extends AbstractController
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
            'SELECT DISTINCT key_type_id FROM acme_accounts WHERE key_type_id = :key_type_id ORDER BY key_type_id',
            ['key_type_id' => $id],
        );

        return $this->json(['used' => [] !== $usedRows]);
    }
}
