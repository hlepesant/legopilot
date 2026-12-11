<?php

declare(strict_types=1);

namespace App\Tests\Api;

final class OrganizationProviderTest extends ApiTestCase
{
    public function testCrudLifecycle(): void
    {
        $organization = $this->createOrganization('Org Provider Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $providerIri = $this->providerIri();

        $configuration = $this->createOrganizationProvider($organizationIri, $providerIri);
        $configurationIri = '/api/organization_providers/'.$configuration['id'];

        try {
            self::assertSame($organizationIri, $configuration['organization']);
            self::assertSame($providerIri, $configuration['provider']);
            self::assertSame('Configuration', $configuration['name'] ?? null);

            $response = $this->request('PATCH', $configurationIri, ['name' => 'My configuration']);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame('My configuration', $this->json($response)['name']);

            $response = $this->request('GET', $configurationIri);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame($providerIri, $this->json($response)['provider']);

            $response = $this->request('GET', '/api/organization_providers?organization='.urlencode($organizationIri));
            self::assertSame(200, $response->getStatusCode());
            self::assertSame([$configuration['id']], array_column($this->json($response), 'id'));
        } finally {
            $this->request('DELETE', $configurationIri);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testSameProviderCanBeAssociatedTwice(): void
    {
        $organization = $this->createOrganization('Duplicate Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $providerIri = $this->providerIri();
        $configuration = $this->createOrganizationProvider($organizationIri, $providerIri);
        $secondId = null;

        try {
            $response = $this->request('POST', '/api/organization_providers', [
                'organization' => $organizationIri,
                'provider' => $providerIri,
                'name' => 'Duplicate configuration',
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $secondId = $this->json($response)['id'];
            self::assertNotSame($configuration['id'], $secondId);

            $response = $this->request('GET', '/api/organization_providers?organization='.urlencode($organizationIri));
            self::assertCount(2, $this->json($response));
        } finally {
            $this->request('DELETE', '/api/organization_providers/'.$configuration['id']);
            if (null !== $secondId) {
                $this->request('DELETE', '/api/organization_providers/'.$secondId);
            }
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testNameIsRequired(): void
    {
        $organization = $this->createOrganization('Nameless Org '.bin2hex(random_bytes(4)));

        try {
            $response = $this->request('POST', '/api/organization_providers', [
                'organization' => '/api/organizations/'.$organization['id'],
                'provider' => $this->providerIri(),
                'name' => '',
            ]);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
            self::assertContains('name', array_column($this->json($response)['violations'], 'propertyPath'));
        } finally {
            $this->request('DELETE', '/api/organizations/'.$organization['id']);
        }
    }

    public function testOrganizationIsRequired(): void
    {
        $response = $this->request('POST', '/api/organization_providers', [
            'provider' => $this->providerIri(),
            'name' => 'Configuration',
        ]);

        self::assertSame(422, $response->getStatusCode());
    }
}
