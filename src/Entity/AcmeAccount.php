<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use App\Doctrine\TimestampTzImmutableType;
use App\Repository\AcmeAccountRepository;
use App\State\AcmeAccountProcessor;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Maps the `acme_accounts` table: ACME accounts per organization
 * (email / terms-of-service acceptance, key type and ACME server used).
 */
#[ORM\Entity(repositoryClass: AcmeAccountRepository::class)]
#[ORM\Table(name: 'acme_accounts')]
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
        new Post(processor: AcmeAccountProcessor::class),
        new Delete(),
    ],
    normalizationContext: ['groups' => ['acme_account:read']],
    denormalizationContext: ['groups' => ['acme_account:write']],
    order: ['id' => 'ASC'],
)]
#[ApiFilter(SearchFilter::class, properties: [
    'organization' => 'exact',
    'keyType' => 'exact',
    'server' => 'exact',
    'email' => 'partial',
])]
class AcmeAccount
{
    public const STATUS_PENDING = 'pending';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    #[Groups(['acme_account:read'])]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'organization_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    #[Groups(['acme_account:read', 'acme_account:write'])]
    private ?Organization $organization = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'key_type_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    #[Assert\NotNull]
    #[Groups(['acme_account:read', 'acme_account:write'])]
    private ?AcmeKeyType $keyType = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'server_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    #[Assert\NotNull]
    #[Groups(['acme_account:read', 'acme_account:write'])]
    private ?AcmeServer $server = null;

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank]
    #[Assert\Email]
    #[Assert\Length(max: 255)]
    #[Groups(['acme_account:read', 'acme_account:write'])]
    private string $email = '';

    #[ORM\Column(name: 'accepttos', type: Types::BOOLEAN, options: ['default' => false])]
    #[Groups(['acme_account:read', 'acme_account:write'])]
    private bool $acceptTos = false;

    #[ORM\Column(type: Types::STRING, length: 20, options: ['default' => self::STATUS_PENDING])]
    #[Assert\NotBlank]
    #[Assert\Length(max: 20)]
    #[Groups(['acme_account:read', 'acme_account:write'])]
    private string $status = self::STATUS_PENDING;

    #[ORM\Column(name: 'created_at', type: TimestampTzImmutableType::NAME, options: ['default' => 'now()'])]
    #[Groups(['acme_account:read'])]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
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

    public function getKeyType(): ?AcmeKeyType
    {
        return $this->keyType;
    }

    public function setKeyType(?AcmeKeyType $keyType): static
    {
        $this->keyType = $keyType;

        return $this;
    }

    public function getServer(): ?AcmeServer
    {
        return $this->server;
    }

    public function setServer(?AcmeServer $server): static
    {
        $this->server = $server;

        return $this;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;

        return $this;
    }

    public function isAcceptTos(): bool
    {
        return $this->acceptTos;
    }

    public function setAcceptTos(bool $acceptTos): static
    {
        $this->acceptTos = $acceptTos;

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

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
