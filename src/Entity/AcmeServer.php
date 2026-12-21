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
use App\Repository\AcmeServerRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Maps the `acme_servers` table: the ACME servers (CA shortcodes) catalog.
 */
#[ORM\Entity(repositoryClass: AcmeServerRepository::class)]
#[ORM\Table(name: 'acme_servers')]
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
        new Post(),
        new Patch(),
        new Delete(),
    ],
    normalizationContext: ['groups' => ['acme_server:read']],
    denormalizationContext: ['groups' => ['acme_server:write']],
    order: ['id' => 'ASC'],
)]
#[ApiFilter(SearchFilter::class, properties: ['shortcode' => 'partial', 'status' => 'exact', 'eab' => 'exact'])]
class AcmeServer
{
    public const STATUS_DISABLE = 'disable';
    public const STATUS_ENABLE = 'enable';

    public const STATUSES = [self::STATUS_DISABLE, self::STATUS_ENABLE];

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    #[Groups(['acme_server:read'])]
    private ?int $id = null;

    #[ORM\Column(type: Types::STRING, unique: true)]
    #[Assert\NotBlank]
    #[Groups(['acme_server:read', 'acme_server:write'])]
    private string $shortcode = '';

    #[ORM\Column(name: 'directory_url', type: Types::TEXT, nullable: true)]
    #[Assert\Url]
    #[Groups(['acme_server:read', 'acme_server:write'])]
    private ?string $directoryUrl = null;

    #[ORM\Column(name: 'directory_api', type: Types::TEXT, nullable: true)]
    #[Assert\Length(max: 253)]
    #[Groups(['acme_server:read', 'acme_server:write'])]
    private ?string $directoryApi = null;

    #[ORM\Column(type: Types::STRING, length: 10, options: ['default' => self::STATUS_DISABLE])]
    #[Assert\NotBlank]
    #[Assert\Choice(choices: self::STATUSES)]
    #[Assert\Length(max: 10)]
    #[Groups(['acme_server:read', 'acme_server:write'])]
    private string $status = self::STATUS_DISABLE;

    /**
     * Whether this server requires External Account Binding (EAB)
     * credentials at account registration
     * (`meta.externalAccountRequired` of its directory).
     */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    #[Groups(['acme_server:read', 'acme_server:write'])]
    private bool $eab = false;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getShortcode(): string
    {
        return $this->shortcode;
    }

    public function setShortcode(string $shortcode): static
    {
        $this->shortcode = $shortcode;

        return $this;
    }

    public function getDirectoryUrl(): ?string
    {
        return $this->directoryUrl;
    }

    public function setDirectoryUrl(?string $directoryUrl): static
    {
        $this->directoryUrl = $directoryUrl;

        return $this;
    }

    public function getDirectoryApi(): ?string
    {
        return $this->directoryApi;
    }

    public function setDirectoryApi(?string $directoryApi): static
    {
        $this->directoryApi = $directoryApi;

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

    public function isEab(): bool
    {
        return $this->eab;
    }

    public function setEab(bool $eab): static
    {
        $this->eab = $eab;

        return $this;
    }
}
