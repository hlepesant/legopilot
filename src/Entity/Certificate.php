<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\OrderFilter;
use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use App\Doctrine\TimestampTzImmutableType;
use App\Repository\CertificateRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Maps the `acme_certificates` table: the certificate obtained for a request.
 *
 * The request (domain, SANs, organization, provider, ...) is serialized
 * inside the certificate (certificate:read group).
 */
#[ORM\Entity(repositoryClass: CertificateRepository::class)]
#[ORM\Table(name: 'acme_certificates')]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['certificateRequest'], message: 'A certificate already exists for this request.')]
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
        new Post(),
        new Put(),
        new Patch(),
        new Delete(),
    ],
    normalizationContext: ['groups' => ['certificate:read']],
    denormalizationContext: ['groups' => ['certificate:write']],
    order: ['createdAt' => 'DESC'],
)]
#[ApiFilter(SearchFilter::class, properties: [
    'certificateRequest' => 'exact',
    'status' => 'exact',
])]
#[ApiFilter(OrderFilter::class, properties: ['status', 'expiresAt', 'createdAt'])]
class Certificate
{
    public const KEY_TYPES = ['rsa2048', 'rsa3072', 'rsa4096', 'rsa8192', 'ec256', 'ec384'];
    public const STATUSES = ['valid', 'expired', 'revoked'];

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    #[Groups(['certificate:read'])]
    private ?int $id = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(name: 'certificate_request_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    #[Groups(['certificate:read', 'certificate:write'])]
    private ?CertificateRequest $certificateRequest = null;

    #[ORM\Column(type: Types::TEXT, options: ['default' => 'valid'])]
    #[Assert\Choice(choices: self::STATUSES)]
    #[Groups(['certificate:read', 'certificate:write'])]
    private string $status = 'valid';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Groups(['certificate:read', 'certificate:write'])]
    private ?string $storagePath = null;

    #[ORM\Column(name: 'issued_at', type: TimestampTzImmutableType::NAME, nullable: true)]
    #[Groups(['certificate:read', 'certificate:write'])]
    private ?\DateTimeImmutable $issuedAt = null;

    #[ORM\Column(name: 'expires_at', type: TimestampTzImmutableType::NAME, nullable: true)]
    #[Groups(['certificate:read', 'certificate:write'])]
    private ?\DateTimeImmutable $expiresAt = null;

    #[ORM\Column(name: 'created_at', type: TimestampTzImmutableType::NAME, options: ['default' => 'now()'])]
    #[Groups(['certificate:read'])]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: TimestampTzImmutableType::NAME, options: ['default' => 'now()'])]
    #[Groups(['certificate:read'])]
    private \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    #[ORM\PreUpdate]
    public function touchUpdatedAt(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context): void
    {
        if (null !== $this->issuedAt && null !== $this->expiresAt && $this->expiresAt <= $this->issuedAt) {
            $context->buildViolation('The expiration date must be after the issue date.')
                ->atPath('expiresAt')
                ->addViolation();
        }
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCertificateRequest(): ?CertificateRequest
    {
        return $this->certificateRequest;
    }

    public function setCertificateRequest(?CertificateRequest $certificateRequest): static
    {
        $this->certificateRequest = $certificateRequest;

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

    public function getStoragePath(): ?string
    {
        return $this->storagePath;
    }

    public function setStoragePath(?string $storagePath): static
    {
        $this->storagePath = $storagePath;

        return $this;
    }

    public function getIssuedAt(): ?\DateTimeImmutable
    {
        return $this->issuedAt;
    }

    public function setIssuedAt(?\DateTimeImmutable $issuedAt): static
    {
        $this->issuedAt = $issuedAt;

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

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
