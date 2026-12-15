<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Organization;

final class OrganizationTest extends ApiTestCase
{
    public function testCollectionContainsSeededOrganizations(): void
    {
        $response = $this->request('GET', '/api/organizations');

        self::assertSame(200, $response->getStatusCode());
        $names = array_column($this->json($response), 'name');
        self::assertContains('Lepesant', $names);
        self::assertContains('Mist', $names);
    }

    public function testCrudLifecycle(): void
    {
        $name = 'Test Org '.bin2hex(random_bytes(4));
        $organization = $this->createOrganization($name);
        $uri = '/api/organizations/'.$organization['id'];

        try {
            $response = $this->request('GET', $uri);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame($name, $this->json($response)['name']);

            $renamed = $name.' (renamed)';
            $response = $this->request('PATCH', $uri, ['name' => $renamed]);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame($renamed, $this->json($response)['name']);
        } finally {
            self::assertSame(204, $this->request('DELETE', $uri)->getStatusCode());
        }

        self::assertSame(404, $this->request('GET', $uri)->getStatusCode());
    }

    public function testDuplicateNameIsRejected(): void
    {
        $name = 'Duplicate Org '.bin2hex(random_bytes(4));
        $organization = $this->createOrganization($name);

        try {
            $response = $this->request('POST', '/api/organizations', ['name' => $name]);
            self::assertSame(422, $response->getStatusCode());
        } finally {
            $this->request('DELETE', '/api/organizations/'.$organization['id']);
        }
    }

    public function testBlankNameIsRejected(): void
    {
        $response = $this->request('POST', '/api/organizations', ['name' => '']);

        self::assertSame(422, $response->getStatusCode());
    }

    public function testDeleteIsASoftDelete(): void
    {
        $name = 'Soft Deleted Org '.bin2hex(random_bytes(4));
        $organization = $this->createOrganization($name);
        $uri = '/api/organizations/'.$organization['id'];

        self::assertSame(204, $this->request('DELETE', $uri)->getStatusCode());

        // Hidden from the API...
        self::assertSame(404, $this->request('GET', $uri)->getStatusCode());
        $names = array_column($this->json($this->request('GET', '/api/organizations')), 'name');
        self::assertNotContains($name, $names);

        // ...but the row is kept with the "deleted" status.
        $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
        $entityManager->clear();
        $stored = $entityManager->getRepository(Organization::class)->find($organization['id']);
        self::assertNotNull($stored);
        self::assertSame(Organization::STATUS_DELETED, $stored->getStatus());
    }

    public function testMemberCannotCreateOrganization(): void
    {
        $organization = $this->createOrganization('Member Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $username = 'member-'.bin2hex(random_bytes(4));

        $response = $this->request('POST', '/api/users', [
            'username' => $username,
            'email' => $username.'@example.com',
            'password' => 's3cret-pass',
            'role' => 'member',
            'organization' => $organizationIri,
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $user = $this->json($response);

        try {
            $this->token = null;
            $this->authenticate($username.'@example.com', 's3cret-pass');

            $response = $this->request('POST', '/api/organizations', ['name' => 'Forbidden '.bin2hex(random_bytes(4))]);
            self::assertSame(403, $response->getStatusCode());
        } finally {
            $this->authenticate();
            $this->request('DELETE', '/api/users/'.$user['id']);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testUsedReportsAssociatedUsersAccountsProvidersAndCertificates(): void
    {
        $organization = $this->createOrganization('Used Org '.bin2hex(random_bytes(4)));
        $organizationId = $organization['id'];
        $organizationIri = '/api/organizations/'.$organizationId;
        $usedUri = '/api/organizations/'.$organizationId.'/used';

        $userId = null;
        $organizationProviderIri = null;
        $accountId = null;
        $certificateRequestIri = null;
        $certificateIri = null;

        try {
            $response = $this->request('GET', $usedUri);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame([
                'used' => false,
                'users' => false,
                'accounts' => false,
                'providers' => false,
                'certificates' => false,
            ], $this->json($response));

            $username = 'used-'.bin2hex(random_bytes(4));
            $response = $this->request('POST', '/api/users', [
                'username' => $username,
                'email' => $username.'@example.com',
                'password' => 's3cret-pass',
                'role' => 'member',
                'organization' => $organizationIri,
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $userId = $this->json($response)['id'];

            $usage = $this->json($this->request('GET', $usedUri));
            self::assertTrue($usage['used']);
            self::assertTrue($usage['users']);
            self::assertFalse($usage['accounts']);
            self::assertFalse($usage['providers']);
            self::assertFalse($usage['certificates']);

            $organizationProvider = $this->createOrganizationProvider($organizationIri, $this->providerIri());
            $organizationProviderIri = '/api/organization_providers/'.$organizationProvider['id'];

            $usage = $this->json($this->request('GET', $usedUri));
            self::assertTrue($usage['used']);
            self::assertTrue($usage['providers']);
            self::assertFalse($usage['accounts']);
            self::assertFalse($usage['certificates']);

            $accountId = $this->persistAcmeAccount((int) $organizationId);

            $usage = $this->json($this->request('GET', $usedUri));
            self::assertTrue($usage['used']);
            self::assertTrue($usage['accounts']);
            self::assertFalse($usage['certificates']);

            $response = $this->request('POST', '/api/certificate_requests', [
                'organization' => $organizationIri,
                'organizationProvider' => $organizationProviderIri,
                'account' => '/api/acme_accounts/'.$accountId,
                'domain' => 'used.example.com',
                'sans' => [],
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $certificateRequestIri = '/api/certificate_requests/'.$this->json($response)['id'];

            // A request alone is not a certificate yet.
            $usage = $this->json($this->request('GET', $usedUri));
            self::assertFalse($usage['certificates']);

            $response = $this->request('POST', '/api/certificates', [
                'certificateRequest' => $certificateRequestIri,
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $certificateIri = '/api/certificates/'.$this->json($response)['id'];

            $usage = $this->json($this->request('GET', $usedUri));
            self::assertSame([
                'used' => true,
                'users' => true,
                'accounts' => true,
                'providers' => true,
                'certificates' => true,
            ], $usage);
        } finally {
            if (null !== $certificateIri) {
                $this->request('DELETE', $certificateIri);
            }
            if (null !== $certificateRequestIri) {
                $this->request('DELETE', $certificateRequestIri);
            }
            if (null !== $accountId) {
                $this->request('DELETE', '/api/acme_accounts/'.$accountId);
            }
            if (null !== $organizationProviderIri) {
                $this->request('DELETE', $organizationProviderIri);
            }
            if (null !== $userId) {
                $this->request('DELETE', '/api/users/'.$userId);
            }
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testUnknownOrganizationReturns404(): void
    {
        self::assertSame(404, $this->request('GET', '/api/organizations/999999')->getStatusCode());
    }
}
