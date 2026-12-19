<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use App\Repository\AcmeKeyTypeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Maps the `acme_key_types` table: the ACME key types catalog.
 */
#[ORM\Entity(repositoryClass: AcmeKeyTypeRepository::class)]
#[ORM\Table(name: 'acme_key_types')]
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
        new Post(),
        new Patch(),
        new Delete(),
    ],
    normalizationContext: ['groups' => ['acme_key_type:read']],
    denormalizationContext: ['groups' => ['acme_key_type:write']],
    order: ['id' => 'ASC'],
)]
#[ApiFilter(SearchFilter::class, properties: ['type' => 'partial', 'status' => 'exact'])]
class AcmeKeyType
{
    public const STATUS_DISABLE = 'disable';
    public const STATUS_ENABLE = 'enable';

    public const STATUSES = [self::STATUS_DISABLE, self::STATUS_ENABLE];
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    #[Groups(['acme_key_type:read'])]
    private ?int $id = null;

    #[ORM\Column(type: Types::TEXT, unique: true)]
    #[Assert\NotBlank]
    #[Groups(['acme_key_type:read', 'acme_key_type:write'])]
    private string $type = '';

    #[ORM\Column(type: Types::STRING, length: 10, options: ['default' => self::STATUS_DISABLE])]
    #[Assert\NotBlank]
    #[Assert\Choice(choices: self::STATUSES)]
    #[Assert\Length(max: 20)]
    #[Groups(['acme_key_type:read', 'acme_key_type:write'])]
    private string $status = self::STATUS_DISABLE;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;

        return $this;
    }
}
