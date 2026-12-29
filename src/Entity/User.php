<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\OrderFilter;
use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use App\Doctrine\TimestampTzImmutableType;
use App\Repository\UserRepository;
use App\State\UserPasswordProcessor;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Maps the `users` table of sql/lego.sql.
 */
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'users')]
#[UniqueEntity(fields: ['username'], message: 'A user with this username already exists.')]
#[UniqueEntity(fields: ['email'], message: 'A user with this email already exists.')]
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
        new Post(processor: UserPasswordProcessor::class),
        new Put(processor: UserPasswordProcessor::class),
        new Patch(processor: UserPasswordProcessor::class),
        new Delete(),
    ],
    normalizationContext: ['groups' => ['user:read']],
    denormalizationContext: ['groups' => ['user:write']],
    order: ['username' => 'ASC'],
)]
#[ApiFilter(SearchFilter::class, properties: [
    'username' => 'partial',
    'email' => 'partial',
    'role' => 'exact',
    'organization' => 'exact',
])]
#[ApiFilter(OrderFilter::class, properties: ['username', 'email', 'role', 'createdAt'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    public const ROLES = ['admin', 'manager', 'member'];
    public const STATUS_ACTIVE = 'active';
    public const STATUS_DISABLED = 'disabled';
    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_DISABLED];

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    #[Groups(['user:read'])]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'users')]
    #[ORM\JoinColumn(name: 'organization_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    #[Groups(['user:read', 'user:write'])]
    private ?Organization $organization = null;

    #[ORM\Column(type: Types::TEXT, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[Groups(['user:read', 'user:write'])]
    private string $username = '';

    #[ORM\Column(type: Types::TEXT, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Email]
    #[Assert\Length(max: 255)]
    #[Groups(['user:read', 'user:write'])]
    private string $email = '';

    /**
     * Hash du mot de passe : jamais exposé par l'API.
     */
    #[ORM\Column(type: Types::TEXT)]
    private ?string $password = null;

    /**
     * Mot de passe en clair fourni par le client (champ "password" de l'API).
     * Haché dans UserPasswordProcessor puis effacé ; jamais persisté.
     */
    #[Assert\Length(min: 8, max: 4096, minMessage: 'The password must be at least {{ limit }} characters long.')]
    #[Groups(['user:write'])]
    #[SerializedName('password')]
    #[ApiProperty(readable: false, writable: true, description: 'Plain password (write-only).')]
    private ?string $plainPassword = null;

    #[ORM\Column(type: Types::TEXT, options: ['default' => 'member'])]
    #[Assert\Choice(choices: self::ROLES)]
    #[Groups(['user:read', 'user:write'])]
    private string $role = 'member';

    #[ORM\Column(type: Types::TEXT, options: ['default' => 'active'])]
    #[Assert\Choice(choices: self::STATUSES)]
    #[Groups(['user:read', 'user:write'])]
    private string $status = self::STATUS_ACTIVE;

    #[ORM\Column(name: 'created_at', type: TimestampTzImmutableType::NAME, options: ['default' => 'now()'])]
    #[Groups(['user:read'])]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        $roles = ['ROLE_USER'];

        if ('admin' === $this->role) {
            $roles[] = 'ROLE_ADMIN';
        } elseif ('manager' === $this->role) {
            $roles[] = 'ROLE_MANAGER';
        } elseif ('member' === $this->role) {
            $roles[] = 'ROLE_MEMBER';
        }

        return array_values(array_unique($roles));
    }

    public function eraseCredentials(): void
    {
        $this->plainPassword = null;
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

    public function getUsername(): string
    {
        return $this->username;
    }

    public function setUsername(string $username): static
    {
        $this->username = $username;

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

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;

        return $this;
    }

    public function getPlainPassword(): ?string
    {
        return $this->plainPassword;
    }

    public function setPlainPassword(?string $plainPassword): static
    {
        $this->plainPassword = $plainPassword;

        return $this;
    }

    public function getRole(): string
    {
        return $this->role;
    }

    public function setRole(string $role): static
    {
        $this->role = $role;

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

    public function isActive(): bool
    {
        return self::STATUS_ACTIVE === $this->status;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
