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
use App\Doctrine\TextArrayType;
use App\Doctrine\TimestampTzImmutableType;
use App\Repository\CertificateRequestRepository;
use App\State\CertificateRequestDeleteProcessor;
use App\State\CertificateRequestProcessor;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Maps the `acme_certificate_requests` table: what is sent to the ACME server.
 */
#[ORM\Entity(repositoryClass: CertificateRequestRepository::class)]
#[ORM\Table(name: 'acme_certificate_requests')]
#[ORM\HasLifecycleCallbacks]
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
        new Post(processor: CertificateRequestProcessor::class),
        new Put(),
        new Patch(),
        new Delete(processor: CertificateRequestDeleteProcessor::class),
    ],
    normalizationContext: ['groups' => ['request:read']],
    denormalizationContext: ['groups' => ['request:write']],
    order: ['createdAt' => 'DESC'],
)]
#[ApiFilter(SearchFilter::class, properties: [
    'organization' => 'exact',
    'organizationProvider' => 'exact',
    'account' => 'exact',
    'status' => 'exact',
    'domain' => 'partial',
])]
#[ApiFilter(OrderFilter::class, properties: ['domain', 'status', 'createdAt'])]
class CertificateRequest
{
    public const KEY_TYPES = Certificate::KEY_TYPES;
    public const STATUSES = ['pending', 'processing', 'valid', 'error'];

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    #[Groups(['request:read', 'certificate:read'])]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'organization_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    #[Groups(['request:read', 'request:write', 'certificate:read'])]
    private ?Organization $organization = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'organization_provider_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    #[Assert\NotNull]
    #[Groups(['request:read', 'request:write', 'certificate:read'])]
    private ?OrganizationProvider $organizationProvider = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'account_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    #[Assert\NotNull]
    #[Groups(['request:read', 'request:write', 'certificate:read'])]
    private ?AcmeAccount $account = null;

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[Assert\Regex(pattern: '/^[^A-Z]*$/', message: 'The domain must be lowercase.')]
    #[Groups(['request:read', 'request:write', 'certificate:read'])]
    private string $domain = '';

    /** @var list<string> */
    #[ORM\Column(type: TextArrayType::NAME, options: ['default' => '{}'])]
    #[Assert\All([new Assert\NotBlank()])]
    #[Groups(['request:read', 'request:write', 'certificate:read'])]
    private array $sans = [];

    #[ORM\Column(type: Types::TEXT, options: ['default' => 'ec256'])]
    #[Assert\Choice(choices: self::KEY_TYPES)]
    #[Groups(['request:read', 'request:write', 'certificate:read'])]
    private string $keyType = 'ec256';

    #[ORM\Column(type: Types::TEXT, options: ['default' => 'pending'])]
    #[Assert\Choice(choices: self::STATUSES)]
    #[Groups(['request:read', 'request:write', 'certificate:read'])]
    private string $status = 'pending';

    #[ORM\Column(name: 'created_at', type: TimestampTzImmutableType::NAME, options: ['default' => 'now()'])]
    #[Groups(['request:read'])]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: TimestampTzImmutableType::NAME, options: ['default' => 'now()'])]
    #[Groups(['request:read'])]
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
        if (null !== $this->organization && null !== $this->organizationProvider
            && $this->organizationProvider->getOrganization()?->getId() !== $this->organization->getId()) {
            $context->buildViolation('The organization provider must belong to the selected organization.')
                ->atPath('organizationProvider')
                ->addViolation();
        }

        if (null !== $this->organization && null !== $this->account
            && $this->account->getOrganization()?->getId() !== $this->organization->getId()) {
            $context->buildViolation('The ACME account must belong to the selected organization.')
                ->atPath('account')
                ->addViolation();
        }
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

    public function getOrganizationProvider(): ?OrganizationProvider
    {
        return $this->organizationProvider;
    }

    public function setOrganizationProvider(?OrganizationProvider $organizationProvider): static
    {
        $this->organizationProvider = $organizationProvider;

        return $this;
    }

    public function getAccount(): ?AcmeAccount
    {
        return $this->account;
    }

    public function setAccount(?AcmeAccount $account): static
    {
        $this->account = $account;

        return $this;
    }

    public function getDomain(): string
    {
        return $this->domain;
    }

    public function setDomain(string $domain): static
    {
        $this->domain = $domain;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getSans(): array
    {
        return $this->sans;
    }

    /**
     * @param list<string> $sans
     */
    public function setSans(array $sans): static
    {
        $this->sans = array_values($sans);

        return $this;
    }

    public function getKeyType(): string
    {
        return $this->keyType;
    }

    public function setKeyType(string $keyType): static
    {
        $this->keyType = $keyType;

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

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
