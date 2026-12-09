<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AcmeKeyType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AcmeKeyType>
 */
class AcmeKeyTypeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AcmeKeyType::class);
    }
}
