<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Provider;
use App\Entity\ProviderParameter;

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

    public function testCreateProvider(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $code = 'tmp-provider-'.$suffix;

        $response = $this->request('POST', '/api/providers', ['code' => $code, 'name' => 'Tmp Provider '.$suffix]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $created = $this->json($response);
        self::assertSame($code, $created['code']);
        self::assertSame('Tmp Provider '.$suffix, $created['name']);

        try {
            $response = $this->request('POST', '/api/providers', ['code' => $code, 'name' => 'Duplicate '.$suffix]);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
            self::assertContains('code', array_column($this->json($response)['violations'], 'propertyPath'));

            $response = $this->request('POST', '/api/providers', ['code' => '', 'name' => '']);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
            $paths = array_column($this->json($response)['violations'], 'propertyPath');
            self::assertContains('code', $paths);
            self::assertContains('name', $paths);
        } finally {
            $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
            $entityManager->clear();
            $stored = $entityManager->getRepository(Provider::class)->find($created['id']);
            if (null !== $stored) {
                $entityManager->remove($stored);
                $entityManager->flush();
            }
        }
    }

    public function testUnusedProviderCanBeDeleted(): void
    {
        $provider = $this->createTempProvider();
        $providerIri = '/api/providers/'.$provider['id'];
        $parameterIds = [];

        foreach ([['TMP_DEL_SECRET', true, false], ['TMP_DEL_PLAIN', false, true]] as [$name, $secret, $required]) {
            $response = $this->request('POST', '/api/provider_parameters', [
                'provider' => $providerIri,
                'name' => $name,
                'secret' => $secret,
                'required' => $required,
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $parameterIds[] = $this->json($response)['id'];
        }

        try {
            $response = $this->request('GET', $providerIri.'/used');
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame(['used' => false], $this->json($response));

            self::assertSame(204, $this->request('DELETE', $providerIri)->getStatusCode());
            self::assertSame(404, $this->request('GET', $providerIri)->getStatusCode());

            // The provider's parameters were deleted first (none left behind).
            $response = $this->request('GET', '/api/provider_parameters?provider='.urlencode($providerIri));
            self::assertSame([], $this->json($response));
            $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
            $entityManager->clear();
            foreach ($parameterIds as $parameterId) {
                self::assertNull($entityManager->getRepository(ProviderParameter::class)->find($parameterId));
            }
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
            $storedProvider = $entityManager->getRepository(Provider::class)->find($provider['id']);
            if (null !== $storedProvider) {
                $entityManager->remove($storedProvider);
                $entityManager->flush();
            }
        }
    }

    public function testProviderUsedByOrganizationIsReportedUsed(): void
    {
        $organization = $this->createOrganization('Used Provider Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $provider = $this->createTempProvider();
        $providerIri = '/api/providers/'.$provider['id'];
        $organizationProvider = $this->createOrganizationProvider($organizationIri, $providerIri);

        try {
            $response = $this->request('GET', $providerIri.'/used');
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame(['used' => true], $this->json($response));
        } finally {
            $this->request('DELETE', '/api/organization_providers/'.$organizationProvider['id']);
            $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
            $entityManager->clear();
            $stored = $entityManager->getRepository(Provider::class)->find($provider['id']);
            if (null !== $stored) {
                $entityManager->remove($stored);
                $entityManager->flush();
            }
            $this->request('DELETE', $organizationIri);
        }
    }

    /**
     * @return array{id: int, code: string, name: string}
     */
    private function createTempProvider(): array
    {
        $suffix = bin2hex(random_bytes(4));
        $response = $this->request('POST', '/api/providers', [
            'code' => 'tmp-used-'.$suffix,
            'name' => 'Tmp Used '.$suffix,
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return $this->json($response);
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
