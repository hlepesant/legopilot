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

    public function testDuplicateConfigurationIsRejected(): void
    {
        $organization = $this->createOrganization('Duplicate Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $providerIri = $this->providerIri();
        $configuration = $this->createOrganizationProvider($organizationIri, $providerIri);

        try {
            $response = $this->request('POST', '/api/organization_providers', [
                'organization' => $organizationIri,
                'provider' => $providerIri,
            ]);
            self::assertSame(422, $response->getStatusCode());
        } finally {
            $this->request('DELETE', '/api/organization_providers/'.$configuration['id']);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testOrganizationIsRequired(): void
    {
        $response = $this->request('POST', '/api/organization_providers', [
            'provider' => $this->providerIri(),
        ]);

        self::assertSame(422, $response->getStatusCode());
    }
}
