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
use App\Doctrine\TimestampTzImmutableType;
use App\Dto\ApiKeyCreationResponse;
use App\Repository\ApiKeyRepository;
use App\State\ApiKeyProcessor;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Maps the `api_keys` table: an API key belonging to an organization,
 * authenticating cURL downloads of certificates (and their keys) for
 * the certificate requests it is linked to in
 * `api_key_certificate_requests`.
 *
 * Only the SHA-256 hash of the token is stored (`key_hash`, never
 * exposed by the API): the plain token is generated at creation time
 * and returned once in {@see ApiKeyCreationResponse}.
 */
#[ORM\Entity(repositoryClass: ApiKeyRepository::class)]
#[ORM\Table(name: 'api_keys')]
#[ORM\HasLifecycleCallbacks]
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
        new Post(
            processor: ApiKeyProcessor::class,
            output: ApiKeyCreationResponse::class,
            normalizationContext: ['groups' => ['api_key:creation:read']],
        ),
        new Patch(),
        new Delete(),
    ],
    normalizationContext: ['groups' => ['api_key:read']],
    denormalizationContext: ['groups' => ['api_key:write']],
    order: ['id' => 'ASC'],
)]
#[ApiFilter(SearchFilter::class, properties: [
    'organization' => 'exact',
    'status' => 'exact',
    'name' => 'partial',
])]
class ApiKey
{
    public const STATUS_DISABLE = 'disable';
    public const STATUS_ENABLE = 'enable';

    public const STATUSES = [self::STATUS_DISABLE, self::STATUS_ENABLE];

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    #[Groups(['api_key:read'])]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'organization_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    #[Groups(['api_key:read', 'api_key:write'])]
    private ?Organization $organization = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'created_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    #[Groups(['api_key:read'])]
    private ?User $createdBy = null;

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[Groups(['api_key:read', 'api_key:write'])]
    private string $name = '';

    /**
     * SHA-256 (hex) of the plain token. Never exposed by the API.
     */
    #[ORM\Column(name: 'key_hash', type: Types::TEXT, unique: true)]
    private string $keyHash = '';

    #[ORM\Column(type: Types::STRING, length: 10, options: ['default' => self::STATUS_DISABLE])]
    #[Assert\NotBlank]
    #[Assert\Choice(choices: self::STATUSES)]
    #[Assert\Length(max: 20)]
    #[Groups(['api_key:read', 'api_key:write'])]
    private string $status = self::STATUS_DISABLE;

    #[ORM\Column(name: 'expires_at', type: TimestampTzImmutableType::NAME, nullable: true)]
    #[Groups(['api_key:read', 'api_key:write'])]
    private ?\DateTimeImmutable $expiresAt = null;

    #[ORM\Column(name: 'last_used_at', type: TimestampTzImmutableType::NAME, nullable: true)]
    #[Groups(['api_key:read'])]
    private ?\DateTimeImmutable $lastUsedAt = null;

    /**
     * Number of successful cURL downloads authenticated with this key.
     */
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    #[Groups(['api_key:read'])]
    private int $counter = 0;

    #[ORM\Column(name: 'created_at', type: TimestampTzImmutableType::NAME, options: ['default' => 'now()'])]
    #[Groups(['api_key:read'])]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: TimestampTzImmutableType::NAME, nullable: true)]
    #[Groups(['api_key:read'])]
    private ?\DateTimeImmutable $updatedAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    #[ORM\PreUpdate]
    public function touchUpdatedAt(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOrganization(): ?Organization
    {
        return $this->organization;
    }

    public function setOrganization(?Organization $organization): static
    {
        $this->organization = $organization;

        return $this;
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }

    public function setCreatedBy(?User $createdBy): static
    {
        $this->createdBy = $createdBy;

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

    public function getKeyHash(): string
    {
        return $this->keyHash;
    }

    public function setKeyHash(string $keyHash): static
    {
        $this->keyHash = $keyHash;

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

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function setExpiresAt(?\DateTimeImmutable $expiresAt): static
    {
        $this->expiresAt = $expiresAt;

        return $this;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function setLastUsedAt(?\DateTimeImmutable $lastUsedAt): static
    {
        $this->lastUsedAt = $lastUsedAt;

        return $this;
    }

    public function getCounter(): int
    {
        return $this->counter;
    }

    public function setCounter(int $counter): static
    {
        $this->counter = $counter;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(?\DateTimeImmutable $updatedAt): static
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }
}
