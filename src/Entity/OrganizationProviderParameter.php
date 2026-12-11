<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use App\Doctrine\TimestampTzImmutableType;
use App\Repository\OrganizationProviderParameterRepository;
use App\State\OrganizationProviderParameterProcessor;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Maps the `organization_acme_provider_parameters` table: the value of a
 * provider parameter for an organization. Secret values are stored encrypted
 * (see OrganizationProviderParameterProcessor / SecretValueEncryptor) and are
 * never exposed by the API; a row exists for every parameter of the provider,
 * even when its value was left empty.
 */
#[ORM\Entity(repositoryClass: OrganizationProviderParameterRepository::class)]
#[ORM\Table(name: 'organization_acme_provider_parameters')]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['organizationProvider', 'providerParameter'], message: 'This parameter already has a value for this organization provider.')]
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
        new Post(processor: OrganizationProviderParameterProcessor::class),
    ],
    normalizationContext: ['groups' => ['org_provider_parameter:read']],
    denormalizationContext: ['groups' => ['org_provider_parameter:write']],
    order: ['id' => 'ASC'],
)]
#[ApiFilter(SearchFilter::class, properties: [
    'organizationProvider' => 'exact',
    'providerParameter' => 'exact',
])]
class OrganizationProviderParameter
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    #[Groups(['org_provider_parameter:read'])]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'organization_provider_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    #[Groups(['org_provider_parameter:read', 'org_provider_parameter:write'])]
    private ?OrganizationProvider $organizationProvider = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'provider_parameter_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    #[Assert\NotNull]
    #[Groups(['org_provider_parameter:read', 'org_provider_parameter:write'])]
    private ?ProviderParameter $providerParameter = null;

    #[ORM\Column(name: 'is_secret', type: Types::BOOLEAN)]
    #[Groups(['org_provider_parameter:read'])]
    private bool $secret = false;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Groups(['org_provider_parameter:read', 'org_provider_parameter:write'])]
    private ?string $value = null;

    /**
     * @var string|null raw ciphertext bytes (Doctrine hydrates BLOB columns
     * as a stream resource, hence the untyped property)
     */
    #[ORM\Column(name: 'encrypted_value', type: Types::BLOB, nullable: true)]
    private $encryptedValue = null;

    #[ORM\Column(name: 'updated_at', type: TimestampTzImmutableType::NAME, options: ['default' => 'now()'])]
    #[Groups(['org_provider_parameter:read'])]
    private \DateTimeImmutable $updatedAt;

    public function __construct()
    {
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
        if (null !== $this->organizationProvider && null !== $this->providerParameter
            && $this->providerParameter->getProvider()?->getId() !== $this->organizationProvider->getProvider()?->getId()) {
            $context->buildViolation('The parameter must belong to the organization provider\'s provider.')
                ->atPath('providerParameter')
                ->addViolation();
        }
    }

    public function getId(): ?int
    {
        return $this->id;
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

    public function getProviderParameter(): ?ProviderParameter
    {
        return $this->providerParameter;
    }

    public function setProviderParameter(?ProviderParameter $providerParameter): static
    {
        $this->providerParameter = $providerParameter;

        return $this;
    }

    public function isSecret(): bool
    {
        return $this->secret;
    }

    public function setSecret(bool $secret): static
    {
        $this->secret = $secret;

        return $this;
    }

    public function getValue(): ?string
    {
        return $this->value;
    }

    public function setValue(?string $value): static
    {
        $this->value = $value;

        return $this;
    }

    public function getEncryptedValue(): ?string
    {
        if (\is_resource($this->encryptedValue)) {
            $this->encryptedValue = stream_get_contents($this->encryptedValue);
        }

        return $this->encryptedValue;
    }

    public function setEncryptedValue(?string $encryptedValue): static
    {
        $this->encryptedValue = $encryptedValue;

        return $this;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
