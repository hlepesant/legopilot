<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use App\Repository\ProviderParameterRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Maps the `acme_provider_parameters` table: the environment variables a lego DNS
 * provider expects (see sql/lego.sql). Read-only.
 */
#[ORM\Entity(repositoryClass: ProviderParameterRepository::class)]
#[ORM\Table(name: 'acme_provider_parameters')]
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
    ],
    normalizationContext: ['groups' => ['provider_parameter:read']],
    order: ['name' => 'ASC'],
)]
#[ApiFilter(SearchFilter::class, properties: ['provider' => 'exact', 'name' => 'partial'])]
class ProviderParameter
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    #[Groups(['provider_parameter:read'])]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'provider_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    #[Groups(['provider_parameter:read'])]
    private ?Provider $provider = null;

    #[ORM\Column(type: Types::TEXT)]
    #[Groups(['provider_parameter:read'])]
    private string $name = '';

    #[ORM\Column(name: 'is_secret', type: Types::BOOLEAN, options: ['default' => false])]
    #[Groups(['provider_parameter:read'])]
    private bool $secret = false;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
    #[Groups(['provider_parameter:read'])]
    private bool $required = true;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProvider(): ?Provider
    {
        return $this->provider;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function isSecret(): bool
    {
        return $this->secret;
    }

    public function isRequired(): bool
    {
        return $this->required;
    }
}
