<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Dto\ApiKeyCreationResponse;
use App\Entity\ApiKey;
use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Generates the plain token for a new API key, stores only its
 * SHA-256 hash, stamps the creator from the current user, persists
 * the key, and returns the creation DTO carrying the plain token
 * (shown once, never retrievable again).
 *
 * @implements ProcessorInterface<ApiKey, ApiKeyCreationResponse>
 */
final class ApiKeyProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private readonly ProcessorInterface $persistProcessor,
        private readonly Security $security,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (!$data instanceof ApiKey) {
            return $data;
        }

        $token = bin2hex(random_bytes(32));
        $data->setKeyHash(hash('sha256', $token));

        $user = $this->security->getUser();
        if ($user instanceof User) {
            $data->setCreatedBy($user);
        }

        $persisted = $this->persistProcessor->process($data, $operation, $uriVariables, $context);

        return ApiKeyCreationResponse::fromEntity($persisted, $token);
    }
}
