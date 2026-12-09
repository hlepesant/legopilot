<?php

declare(strict_types=1);

namespace App\Tests\Api;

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

    public function testParameterIsReadOnly(): void
    {
        $response = $this->request('POST', '/api/provider_parameters', [
            'provider' => $this->providerIri(),
            'name' => 'TEST_PARAMETER',
        ]);

        self::assertContains($response->getStatusCode(), [404, 405]);
    }
}
