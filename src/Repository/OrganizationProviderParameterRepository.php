<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\OrganizationProviderParameter;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OrganizationProviderParameter>
 */
class OrganizationProviderParameterRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OrganizationProviderParameter::class);
    }
}
