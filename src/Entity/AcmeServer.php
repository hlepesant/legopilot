<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use App\Repository\AcmeServerRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Maps the `acme_servers` table: the ACME servers (CA shortcodes) catalog. Read-only.
 */
#[ORM\Entity(repositoryClass: AcmeServerRepository::class)]
#[ORM\Table(name: 'acme_servers')]
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
    ],
    normalizationContext: ['groups' => ['acme_server:read']],
    order: ['id' => 'ASC'],
)]
#[ApiFilter(SearchFilter::class, properties: ['shortcode' => 'partial'])]
class AcmeServer
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    #[Groups(['acme_server:read'])]
    private ?int $id = null;

    #[ORM\Column(type: Types::STRING, unique: true)]
    #[Groups(['acme_server:read'])]
    private string $shortcode = '';

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getShortcode(): string
    {
        return $this->shortcode;
    }
}
