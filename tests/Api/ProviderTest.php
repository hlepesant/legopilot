<?php

declare(strict_types=1);

namespace App\Tests\Api;

final class ProviderTest extends ApiTestCase
{
    public function testCatalogIsExposed(): void
    {
        $response = $this->request('GET', '/api/providers');

        self::assertSame(200, $response->getStatusCode());
        $providers = $this->json($response);
        self::assertGreaterThanOrEqual(252, \count($providers));
        foreach ($providers as $provider) {
            self::assertArrayHasKey('id', $provider);
            self::assertArrayHasKey('code', $provider);
            self::assertArrayHasKey('name', $provider);
        }
    }

    public function testProviderIsReadOnly(): void
    {
        $response = $this->request('POST', '/api/providers', ['code' => 'test', 'name' => 'Test']);

        self::assertContains($response->getStatusCode(), [404, 405]);
    }

    public function testFilterByCode(): void
    {
        $response = $this->request('GET', '/api/providers?code=cloudflare');

        self::assertSame(200, $response->getStatusCode());
        $providers = $this->json($response);
        self::assertNotEmpty($providers);
        foreach ($providers as $provider) {
            self::assertStringContainsString('cloudflare', $provider['code']);
        }
    }
}
