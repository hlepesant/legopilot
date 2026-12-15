<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final class OrganizationController extends AbstractController
{
    public function __construct(
        private readonly ManagerRegistry $registry,
    ) {
    }

    /**
     * Reports whether the organization still has associated records that
     * block its deletion (users, ACME accounts, provider configurations,
     * certificates), so the organizations page can disable Delete.
     */
    public function used(Request $request): JsonResponse
    {
        $id = (int) $request->attributes->get('id');
        $connection = $this->registry->getManager()->getConnection();
        $row = $connection->fetchAssociative(
            <<<'SQL'
                SELECT
                    CASE WHEN EXISTS (SELECT 1 FROM users WHERE organization_id = :id) THEN 1 ELSE 0 END AS has_users,
                    CASE WHEN EXISTS (SELECT 1 FROM acme_accounts WHERE organization_id = :id) THEN 1 ELSE 0 END AS has_accounts,
                    CASE WHEN EXISTS (SELECT 1 FROM organization_acme_providers WHERE organization_id = :id) THEN 1 ELSE 0 END AS has_providers,
                    CASE WHEN EXISTS (
                        SELECT 1
                        FROM acme_certificates c
                        JOIN acme_certificate_requests r ON r.id = c.certificate_request_id
                        WHERE r.organization_id = :id
                    ) THEN 1 ELSE 0 END AS has_certificates
                SQL,
            ['id' => $id],
        );

        $users = 1 === (int) ($row['has_users'] ?? 0);
        $accounts = 1 === (int) ($row['has_accounts'] ?? 0);
        $providers = 1 === (int) ($row['has_providers'] ?? 0);
        $certificates = 1 === (int) ($row['has_certificates'] ?? 0);

        return $this->json([
            'used' => $users || $accounts || $providers || $certificates,
            'users' => $users,
            'accounts' => $accounts,
            'providers' => $providers,
            'certificates' => $certificates,
        ]);
    }
}
