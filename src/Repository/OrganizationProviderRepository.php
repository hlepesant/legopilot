<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\OrganizationProvider;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OrganizationProvider>
 */
class OrganizationProviderRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OrganizationProvider::class);
    }
}
