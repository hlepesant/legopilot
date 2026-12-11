<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final class ProviderController extends AbstractController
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
            'SELECT DISTINCT provider_id FROM organization_acme_providers WHERE provider_id = :provider_id ORDER BY provider_id',
            ['provider_id' => $id],
        );

        return $this->json(['used' => [] !== $usedRows]);
    }
}
