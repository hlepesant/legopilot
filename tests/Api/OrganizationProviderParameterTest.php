<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Encryption\SecretValueEncryptor;
use App\Entity\OrganizationProvider;
use App\Entity\OrganizationProviderParameter;
use App\Entity\Provider;
use App\Entity\ProviderParameter;

final class OrganizationProviderParameterTest extends ApiTestCase
{
    public function testValuesAreStoredEvenWhenEmpty(): void
    {
        $organization = $this->createOrganization('Org Params Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        [$providerId, $parameters] = $this->createProviderWithParameters();
        $otherProviderId = $this->createTempProvider()['id'];
        $otherParameter = $this->createParameter($otherProviderId, 'OTHER_PARAM', false, false);

        $response = $this->request('POST', '/api/organization_providers', [
            'organization' => $organizationIri,
            'provider' => '/api/providers/'.$providerId,
            'name' => 'Configuration',
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $associationId = $this->json($response)['id'];
        $associationIri = '/api/organization_providers/'.$associationId;
        $orgParameterIds = [];

        try {
            // Secret value: encrypted at rest, never exposed in clear.
            $response = $this->request('POST', '/api/organization_provider_parameters', [
                'organizationProvider' => $associationIri,
                'providerParameter' => '/api/provider_parameters/'.$parameters['secret'],
                'value' => 's3cr3t-value',
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $secretRow = $this->json($response);
            $orgParameterIds[] = $secretRow['id'];
            self::assertTrue($secretRow['secret']);
            self::assertNull($secretRow['value'] ?? null);
            self::assertArrayNotHasKey('encryptedValue', $secretRow);

            // Plain value: stored as-is.
            $response = $this->request('POST', '/api/organization_provider_parameters', [
                'organizationProvider' => $associationIri,
                'providerParameter' => '/api/provider_parameters/'.$parameters['plain'],
                'value' => 'plain-value',
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $orgParameterIds[] = $this->json($response)['id'];
            self::assertSame('plain-value', $this->json($response)['value']);

            // Empty value: the row is still created (empty string for plain).
            $response = $this->request('POST', '/api/organization_provider_parameters', [
                'organizationProvider' => $associationIri,
                'providerParameter' => '/api/provider_parameters/'.$parameters['empty'],
                'value' => null,
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $orgParameterIds[] = $this->json($response)['id'];
            self::assertSame('', $this->json($response)['value']);

            // Duplicate for the same association + parameter: rejected.
            $response = $this->request('POST', '/api/organization_provider_parameters', [
                'organizationProvider' => $associationIri,
                'providerParameter' => '/api/provider_parameters/'.$parameters['secret'],
                'value' => 'again',
            ]);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());

            // A parameter of another provider cannot be attached here.
            $response = $this->request('POST', '/api/organization_provider_parameters', [
                'organizationProvider' => $associationIri,
                'providerParameter' => '/api/provider_parameters/'.$otherParameter,
                'value' => 'nope',
            ]);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
            self::assertContains('providerParameter', array_column($this->json($response)['violations'], 'propertyPath'));

            // At rest: secret is ciphertext (decryptable), plain is clear, empty is ''.
            $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
            $entityManager->clear();
            $storedSecret = $entityManager->getRepository(OrganizationProviderParameter::class)->find($orgParameterIds[0]);
            self::assertNotNull($storedSecret);
            self::assertNull($storedSecret->getValue());
            self::assertNotNull($storedSecret->getEncryptedValue());
            self::assertStringNotContainsString('s3cr3t-value', (string) $storedSecret->getEncryptedValue());
            $encryptor = $this->client->getContainer()->get(SecretValueEncryptor::class);
            self::assertSame('s3cr3t-value', $encryptor->decrypt((string) $storedSecret->getEncryptedValue()));
            self::assertTrue($storedSecret->isSecret());
        } finally {
            $this->removeEntities(OrganizationProviderParameter::class, $orgParameterIds);
            $this->request('DELETE', $associationIri);
            $this->removeEntities(ProviderParameter::class, [...array_values($parameters), $otherParameter]);
            $this->removeEntities(Provider::class, [$providerId, $otherProviderId]);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testDeleteAssociationDeletesItsParameters(): void
    {
        $organization = $this->createOrganization('Delete Assoc Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        [$providerId, $parameters] = $this->createProviderWithParameters();

        $response = $this->request('POST', '/api/organization_providers', [
            'organization' => $organizationIri,
            'provider' => '/api/providers/'.$providerId,
            'name' => 'Configuration to delete',
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $associationId = $this->json($response)['id'];
        $associationIri = '/api/organization_providers/'.$associationId;
        $orgParameterIds = [];

        foreach ([[$parameters['secret'], 's3cr3t-value'], [$parameters['plain'], 'plain-value'], [$parameters['empty'], null]] as [$parameterId, $value]) {
            $response = $this->request('POST', '/api/organization_provider_parameters', [
                'organizationProvider' => $associationIri,
                'providerParameter' => '/api/provider_parameters/'.$parameterId,
                'value' => $value,
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $orgParameterIds[] = $this->json($response)['id'];
        }

        try {
            self::assertSame(204, $this->request('DELETE', $associationIri)->getStatusCode());
            self::assertSame(404, $this->request('GET', $associationIri)->getStatusCode());

            $response = $this->request('GET', '/api/organization_provider_parameters?organizationProvider='.urlencode($associationIri));
            self::assertSame([], $this->json($response));

            $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
            $entityManager->clear();
            foreach ($orgParameterIds as $orgParameterId) {
                self::assertNull($entityManager->getRepository(OrganizationProviderParameter::class)->find($orgParameterId));
            }
        } finally {
            $this->removeEntities(OrganizationProviderParameter::class, $orgParameterIds);
            $this->request('DELETE', $associationIri);
            $this->removeEntities(ProviderParameter::class, array_values($parameters));
            $this->removeEntities(Provider::class, [$providerId]);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testEncryptionKeyStatusReflectsPresenceOfAppEncryptionKey(): void
    {
        $response = $this->request('GET', '/api/encryption_key_status');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertTrue($this->json($response)['encryptionKeyConfigured']);

        $previousServer = $_SERVER['APP_ENCRYPTION_KEY'] ?? null;
        $previousEnv = $_ENV['APP_ENCRYPTION_KEY'] ?? null;
        $previousGetenv = getenv('APP_ENCRYPTION_KEY');
        unset($_SERVER['APP_ENCRYPTION_KEY'], $_ENV['APP_ENCRYPTION_KEY']);
        putenv('APP_ENCRYPTION_KEY');

        try {
            $response = $this->request('GET', '/api/encryption_key_status');
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertFalse($this->json($response)['encryptionKeyConfigured']);
            self::assertFalse(SecretValueEncryptor::isConfigured());
        } finally {
            if (null !== $previousServer) {
                $_SERVER['APP_ENCRYPTION_KEY'] = $previousServer;
            }
            if (null !== $previousEnv) {
                $_ENV['APP_ENCRYPTION_KEY'] = $previousEnv;
            }
            if (false !== $previousGetenv) {
                putenv('APP_ENCRYPTION_KEY='.$previousGetenv);
            }
        }
    }

    /**
     * @return array{0: int, 1: array{secret: int, plain: int, empty: int}}
     */
    private function createProviderWithParameters(): array
    {
        $providerId = $this->createTempProvider()['id'];

        return [$providerId, [
            'secret' => $this->createParameter($providerId, 'CHK_SECRET', true, false),
            'plain' => $this->createParameter($providerId, 'CHK_PLAIN', false, true),
            'empty' => $this->createParameter($providerId, 'CHK_EMPTY', false, false),
        ]];
    }

    /**
     * @return array{id: int}
     */
    private function createTempProvider(): array
    {
        $suffix = bin2hex(random_bytes(4));
        $response = $this->request('POST', '/api/providers', [
            'code' => 'tmp-orgparam-'.$suffix,
            'name' => 'Tmp OrgParam '.$suffix,
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return $this->json($response);
    }

    private function createParameter(int $providerId, string $name, bool $secret, bool $required): int
    {
        $response = $this->request('POST', '/api/provider_parameters', [
            'provider' => '/api/providers/'.$providerId,
            'name' => $name,
            'secret' => $secret,
            'required' => $required,
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return $this->json($response)['id'];
    }

    /**
     * @param class-string $entityClass
     * @param list<int>    $ids
     */
    private function removeEntities(string $entityClass, array $ids): void
    {
        $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
        $entityManager->clear();
        foreach ($ids as $id) {
            $stored = $entityManager->getRepository($entityClass)->find($id);
            if (null !== $stored) {
                $entityManager->remove($stored);
            }
        }
        $entityManager->flush();
    }
}
