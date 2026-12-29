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
use App\Dto\AcmeAccountRegistrationResponse;
use App\Repository\AcmeAccountRepository;
use App\State\AcmeAccountDeleteProcessor;
use App\State\AcmeAccountProcessor;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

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
        // The POST queues the form data without persisting it, so it
        // answers with a registration response DTO rather than the entity.
        new Post(processor: AcmeAccountProcessor::class, output: AcmeAccountRegistrationResponse::class),
        new Delete(processor: AcmeAccountDeleteProcessor::class),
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
    public const STATUS_READY = 'ready';
    public const STATUS_ERROR = 'error';
    public const STATUS_UNREGISTERED = 'unregistered';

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

    /**
     * JSON data associated with the registered account (null until stored).
     * Deliberately not exposed through the API serialization groups: such
     * data may contain account key material.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(name: 'account_json', type: Types::JSON, nullable: true)]
    private ?array $accountJson = null;

    /**
     * Account key material (null until stored). Deliberately not exposed
     * through the API serialization groups.
     */
    #[ORM\Column(name: 'account_key', type: Types::TEXT, nullable: true)]
    private ?string $accountKey = null;

    /**
     * External Account Binding key identifier (null unless the server
     * requires EAB or credentials were supplied at registration).
     */
    #[ORM\Column(name: 'eab_kid', type: Types::TEXT, nullable: true)]
    #[Assert\Length(max: 255)]
    #[Groups(['acme_account:read', 'acme_account:write'])]
    private ?string $eabKid = null;

    /**
     * EAB HMAC key, encrypted at rest (libsodium secretbox, raw bytes
     * in the `eab_hmac` column; written by the Python worker at
     * registration). Deliberately not exposed by the API.
     *
     * @var string|null raw ciphertext bytes (Doctrine hydrates BLOB columns
     * as a stream resource, hence the untyped property)
     */
    #[ORM\Column(name: 'eab_hmac', type: Types::BLOB, nullable: true)]
    private $eabHmacEncrypted = null;

    /**
     * Plain EAB HMAC key as submitted by the creation form (transient,
     * never persisted as-is nor serialized back): the registration
     * processor forwards it to the worker, which passes it to
     * `lego accounts register --eab` and stores it encrypted above.
     */
    #[Groups(['acme_account:write'])]
    #[Assert\Length(max: 1024)]
    private ?string $eabHmac = null;

    /**
     * Last operation failure message (registration, rollover,
     * unregistration, recovery, import), written by the Python
     * worker; null until an operation fails. Exposed read-only so
     * the UI can show it (tooltip on the error status); not writable
     * through the API.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Groups(['acme_account:read'])]
    private ?string $error = null;

    #[ORM\Column(name: 'created_at', type: TimestampTzImmutableType::NAME, options: ['default' => 'now()'])]
    #[Groups(['acme_account:read'])]
    private \DateTimeImmutable $createdAt;

    /**
     * When the account private key was last rolled over (null until
     * the first successful rollover). Set by the Python worker when it
     * stores the new key material; read-only through the API.
     */
    #[ORM\Column(name: 'updated_at', type: TimestampTzImmutableType::NAME, nullable: true)]
    #[Groups(['acme_account:read'])]
    private ?\DateTimeImmutable $updatedAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    #[Assert\Callback]
    public function validateEab(ExecutionContextInterface $context): void
    {
        $hasKid = null !== $this->eabKid && '' !== trim($this->eabKid);
        $hasHmac = null !== $this->eabHmac && '' !== trim($this->eabHmac);
        $requiresEab = true === $this->server?->isEab();

        if ($requiresEab) {
            if (!$hasKid) {
                $context->buildViolation('This server requires an EAB key identifier (eabKid).')
                    ->atPath('eabKid')
                    ->addViolation();
            }
            if (!$hasHmac) {
                $context->buildViolation('This server requires an EAB HMAC key (eabHmac).')
                    ->atPath('eabHmac')
                    ->addViolation();
            }

            // No email required: with EAB, some CAs (e.g. Actalis) reject
            // an explicit --email; the worker registers without one and
            // reads the address back from the created account.json.
            return;
        }

        if ('' === trim($this->email)) {
            $context->buildViolation('An email address is required for this server.')
                ->atPath('email')
                ->addViolation();
        }

        if ($hasKid xor $hasHmac) {
            $context->buildViolation('EAB credentials require both eabKid and eabHmac.')
                ->atPath($hasKid ? 'eabHmac' : 'eabKid')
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

    /**
     * @return array<string, mixed>|null
     */
    public function getAccountJson(): ?array
    {
        return $this->accountJson;
    }

    /**
     * @param array<string, mixed>|null $accountJson
     */
    public function setAccountJson(?array $accountJson): static
    {
        $this->accountJson = $accountJson;

        return $this;
    }

    public function getAccountKey(): ?string
    {
        return $this->accountKey;
    }

    public function setAccountKey(?string $accountKey): static
    {
        $this->accountKey = $accountKey;

        return $this;
    }

    public function getEabKid(): ?string
    {
        return $this->eabKid;
    }

    public function setEabKid(?string $eabKid): static
    {
        $this->eabKid = $eabKid;

        return $this;
    }

    public function getEabHmac(): ?string
    {
        return $this->eabHmac;
    }

    public function setEabHmac(?string $eabHmac): static
    {
        $this->eabHmac = $eabHmac;

        return $this;
    }

    public function getEabHmacEncrypted(): ?string
    {
        if (\is_resource($this->eabHmacEncrypted)) {
            $this->eabHmacEncrypted = stream_get_contents($this->eabHmacEncrypted);
        }

        return $this->eabHmacEncrypted;
    }

    public function setEabHmacEncrypted(?string $eabHmacEncrypted): static
    {
        $this->eabHmacEncrypted = $eabHmacEncrypted;

        return $this;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function setError(?string $error): static
    {
        $this->error = $error;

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
