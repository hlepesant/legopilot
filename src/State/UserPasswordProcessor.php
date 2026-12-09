<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Hashes User::$plainPassword into User::$password before persistence.
 *
 * The plain password is write-only: it is never stored nor returned.
 *
 * @implements ProcessorInterface<User, User>
 */
final class UserPasswordProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private readonly ProcessorInterface $persistProcessor,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof User) {
            if (null !== $plainPassword = $data->getPlainPassword()) {
                $data->setPassword($this->passwordHasher->hashPassword($data, $plainPassword));
                $data->setPlainPassword(null);
            } elseif (null === $data->getPassword()) {
                throw new ValidationException(new ConstraintViolationList([
                    new ConstraintViolation('A password is required.', 'A password is required.', [], $data, 'password', null),
                ]));
            }
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }
}
