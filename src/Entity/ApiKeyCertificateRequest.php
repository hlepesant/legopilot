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
use App\Repository\ApiKeyCertificateRequestRepository;
use App\State\ApiKeyCertificateRequestProcessor;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Maps the `api_key_certificate_requests` table: the link between an
 * API key and a certificate request it may download certificates for.
 *
 * In the database, composite foreign keys on (id, organization_id)
 * guarantee that the key and the request belong to the same
 * organization; the denormalized `organization_id` column is populated
 * from the key's organization by
 * {@see ApiKeyCertificateRequestProcessor} (and cross-checked here).
 */
#[ORM\Entity(repositoryClass: ApiKeyCertificateRequestRepository::class)]
#[ORM\Table(name: 'api_key_certificate_requests')]
#[UniqueEntity(fields: ['apiKey', 'certificateRequest'], message: 'This certificate request is already linked to this API key.')]
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
        new Post(processor: ApiKeyCertificateRequestProcessor::class),
        new Delete(),
    ],
    normalizationContext: ['groups' => ['api_key_certificate_request:read']],
    denormalizationContext: ['groups' => ['api_key_certificate_request:write']],
    order: ['id' => 'ASC'],
)]
#[ApiFilter(SearchFilter::class, properties: [
    'apiKey' => 'exact',
    'certificateRequest' => 'exact',
    'organizationId' => 'exact',
])]
class ApiKeyCertificateRequest
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    #[Groups(['api_key_certificate_request:read'])]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'api_key_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    #[Groups(['api_key_certificate_request:read', 'api_key_certificate_request:write'])]
    private ?ApiKey $apiKey = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'certificate_request_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    #[Groups(['api_key_certificate_request:read', 'api_key_certificate_request:write'])]
    private ?CertificateRequest $certificateRequest = null;

    /**
     * Denormalized organization id (from the API key's organization),
     * part of both composite foreign keys in the database schema.
     */
    #[ORM\Column(name: 'organization_id', type: Types::INTEGER)]
    #[Groups(['api_key_certificate_request:read'])]
    private ?int $organizationId = null;

    #[ORM\Column(name: 'created_at', type: TimestampTzImmutableType::NAME, options: ['default' => 'now()'])]
    #[Groups(['api_key_certificate_request:read'])]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context): void
    {
        if (null !== $this->apiKey && null !== $this->certificateRequest
            && $this->apiKey->getOrganization()?->getId() !== $this->certificateRequest->getOrganization()?->getId()) {
            $context->buildViolation('The certificate request must belong to the API key\'s organization.')
                ->atPath('certificateRequest')
                ->addViolation();
        }
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getApiKey(): ?ApiKey
    {
        return $this->apiKey;
    }

    public function setApiKey(?ApiKey $apiKey): static
    {
        $this->apiKey = $apiKey;

        return $this;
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

    public function getOrganizationId(): ?int
    {
        return $this->organizationId;
    }

    public function setOrganizationId(?int $organizationId): static
    {
        $this->organizationId = $organizationId;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
