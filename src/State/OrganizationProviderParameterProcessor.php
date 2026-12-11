<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Encryption\SecretValueEncryptor;
use App\Entity\OrganizationProviderParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Normalizes the submitted value before persistence so that a row always
 * satisfies the table CHECK constraint, even when the value is empty:
 * secret parameters are encrypted into `encrypted_value` (value stays null),
 * plain parameters keep their text value (empty string when left blank).
 *
 * @implements ProcessorInterface<OrganizationProviderParameter, OrganizationProviderParameter>
 */
final class OrganizationProviderParameterProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private readonly ProcessorInterface $persistProcessor,
        private readonly SecretValueEncryptor $encryptor,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof OrganizationProviderParameter
            && null !== ($parameter = $data->getProviderParameter())) {
            // is_secret is copied from the catalog parameter (the column is
            // denormalized for the value/encrypted_value CHECK constraint).
            $data->setSecret($parameter->isSecret());

            if ($parameter->isSecret()) {
                $data->setEncryptedValue($this->encryptor->encrypt($data->getValue() ?? ''));
                $data->setValue(null);
            } else {
                $data->setValue($data->getValue() ?? '');
                $data->setEncryptedValue(null);
            }
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }
}
