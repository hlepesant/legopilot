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
use App\Repository\ProviderRepository;
use App\State\ProviderDeleteProcessor;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Maps the `acme_providers` table (lego DNS provider catalog).
 */
#[ORM\Entity(repositoryClass: ProviderRepository::class)]
#[ORM\Table(name: 'acme_providers')]
#[UniqueEntity(fields: ['code'], message: 'A provider with this code already exists.')]
#[UniqueEntity(fields: ['name'], message: 'A provider with this name already exists.')]
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
        new Post(),
        new Patch(),
        new Delete(processor: ProviderDeleteProcessor::class),
    ],
    normalizationContext: ['groups' => ['provider:read']],
    denormalizationContext: ['groups' => ['provider:write']],
    order: ['name' => 'ASC'],
    // Reference catalog (a few hundred rows): return everything for selects.
    paginationEnabled: false,
)]
#[ApiFilter(SearchFilter::class, properties: ['code' => 'partial', 'name' => 'partial', 'status' => 'exact'])]
class Provider
{
    public const STATUS_ENABLE = 'enable';
    public const STATUS_DISABLE = 'disable';

    public const STATUSES = [self::STATUS_ENABLE, self::STATUS_DISABLE];
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    #[Groups(['provider:read'])]
    private ?int $id = null;

    #[ORM\Column(type: Types::TEXT, unique: true)]
    #[Assert\NotBlank]
    #[Groups(['provider:read', 'provider:write'])]
    private string $code = '';

    #[ORM\Column(type: Types::TEXT, unique: true)]
    #[Assert\NotBlank]
    #[Groups(['provider:read', 'provider:write'])]
    private string $name = '';

    #[ORM\Column(type: Types::STRING, length: 10, options: ['default' => self::STATUS_ENABLE])]
    #[Assert\Choice(choices: self::STATUSES)]
    #[Groups(['provider:read', 'provider:write'])]
    private string $status = self::STATUS_ENABLE;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function setCode(string $code): static
    {
        $this->code = $code;

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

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
