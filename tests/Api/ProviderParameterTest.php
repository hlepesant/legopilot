<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Provider;
use App\Entity\ProviderParameter;

final class ProviderParameterTest extends ApiTestCase
{
    public function testParametersAreFilteredByProvider(): void
    {
        $providerIri = $this->providerIri('infomaniak');

        $response = $this->request('GET', '/api/provider_parameters?provider='.urlencode($providerIri));

        self::assertSame(200, $response->getStatusCode());
        $parameters = $this->json($response);
        self::assertNotEmpty($parameters);
        foreach ($parameters as $parameter) {
            self::assertSame($providerIri, $parameter['provider']);
            self::assertArrayHasKey('name', $parameter);
            self::assertArrayHasKey('secret', $parameter);
            self::assertArrayHasKey('required', $parameter);
        }
        self::assertContains('INFOMANIAK_ACCESS_TOKEN', array_column($parameters, 'name'));
    }

    public function testCreateParameters(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $response = $this->request('POST', '/api/providers', [
            'code' => 'tmp-params-'.$suffix,
            'name' => 'Tmp Params '.$suffix,
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $providerId = $this->json($response)['id'];
        $providerIri = '/api/providers/'.$providerId;
        $parameterIds = [];

        try {
            $response = $this->request('POST', '/api/provider_parameters', [
                'provider' => $providerIri,
                'name' => 'TMP_SECRET_PARAM',
                'secret' => true,
                'required' => false,
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $first = $this->json($response);
            $parameterIds[] = $first['id'];
            self::assertSame($providerIri, $first['provider']);
            self::assertSame('TMP_SECRET_PARAM', $first['name']);
            self::assertTrue($first['secret']);
            self::assertFalse($first['required']);

            $response = $this->request('POST', '/api/provider_parameters', [
                'provider' => $providerIri,
                'name' => 'TMP_REQUIRED_PARAM',
                'secret' => false,
                'required' => true,
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $parameterIds[] = $this->json($response)['id'];

            $response = $this->request('GET', '/api/provider_parameters?provider='.urlencode($providerIri));
            $names = array_column($this->json($response), 'name');
            self::assertContains('TMP_SECRET_PARAM', $names);
            self::assertContains('TMP_REQUIRED_PARAM', $names);

            $response = $this->request('POST', '/api/provider_parameters', [
                'provider' => $providerIri,
                'name' => 'TMP_SECRET_PARAM',
            ]);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
            // Composite (provider, name) uniqueness is reported on the first field.
            self::assertContains('provider', array_column($this->json($response)['violations'], 'propertyPath'));

            $response = $this->request('POST', '/api/provider_parameters', [
                'provider' => $providerIri,
                'name' => '',
            ]);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
            self::assertContains('name', array_column($this->json($response)['violations'], 'propertyPath'));
        } finally {
            $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
            $entityManager->clear();
            foreach ($parameterIds as $parameterId) {
                $stored = $entityManager->getRepository(ProviderParameter::class)->find($parameterId);
                if (null !== $stored) {
                    $entityManager->remove($stored);
                }
            }
            $entityManager->flush();
            $entityManager->clear();
            $provider = $entityManager->getRepository(Provider::class)->find($providerId);
            if (null !== $provider) {
                $entityManager->remove($provider);
                $entityManager->flush();
            }
        }
    }
}
