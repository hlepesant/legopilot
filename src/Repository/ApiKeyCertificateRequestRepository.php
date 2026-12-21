<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ApiKeyCertificateRequest;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ApiKeyCertificateRequest>
 */
final class ApiKeyCertificateRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ApiKeyCertificateRequest::class);
    }
}
