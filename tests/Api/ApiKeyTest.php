<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\ApiKey;
use App\Entity\Organization;
use Symfony\Component\HttpFoundation\Response;

final class ApiKeyTest extends ApiTestCase
{
    public function testCreateKeyReturnsTokenOnceAndStoresHash(): void
    {
        $organization = $this->createOrganization('ApiKey Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];

        try {
            $created = $this->createKey($organizationIri);

            self::assertSame($organizationIri, $created['organization']);
            self::assertSame('enable', $created['status']);
            self::assertSame(0, $created['counter']);
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $created['token']);

            // The plain token and its hash are never exposed again.
            $response = $this->request('GET', '/api/api_keys/'.$created['id']);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            $fetched = $this->json($response);
            self::assertArrayNotHasKey('token', $fetched);
            self::assertArrayNotHasKey('keyHash', $fetched);

            $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
            $entityManager->clear();
            $stored = $entityManager->getRepository(ApiKey::class)->find($created['id']);
            self::assertNotNull($stored);
            self::assertSame(hash('sha256', $created['token']), $stored->getKeyHash());
            self::assertSame($organization['id'], $stored->getOrganization()?->getId());
        } finally {
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testDownloadWithApiKeyArchiveAndFiles(): void
    {
        [$requestIri, $requestId, $organizationIri, $organizationProviderIri, $accountId] = $this->createCertificateRequest();
        $key = null;
        $linkId = null;
        $certificateId = null;

        try {
            $key = $this->createKey($organizationIri);
            $linkId = $this->linkKey($key['id'], $requestIri);

            $response = $this->request('POST', '/api/certificates', [
                'certificateRequest' => $requestIri,
                'status' => 'valid',
                'storagePath' => '/app/.lego/certificates/example.com.crt',
                'crtContent' => "CRT-PEM\n",
                'issuerCrtContent' => "ISSUER-PEM\n",
                'keyContent' => "KEY-PEM\n",
                'jsonContent' => ['id' => 'example.com'],
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $certificateId = $this->json($response)['id'];

            // Archive (default): every stored file.
            $response = $this->apiKeyRequest('/api/certificate-downloads/'.$requestId, $key['token']);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertStringContainsString('application/zip', (string) $response->headers->get('Content-Type'));
            $zip = (string) $response->getContent();
            self::assertStringStartsWith("PK\x03\x04", $zip);
            foreach (['example.com.crt', 'example.com.issuer.crt', 'example.com.key', 'example.com.json'] as $entry) {
                self::assertStringContainsString($entry, $zip);
            }
            self::assertStringContainsString("KEY-PEM\n", $zip);

            // Single files.
            $response = $this->apiKeyRequest('/api/certificate-downloads/'.$requestId.'?file=crt', $key['token']);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame("CRT-PEM\n", (string) $response->getContent());

            $response = $this->apiKeyRequest('/api/certificate-downloads/'.$requestId.'?file=key', $key['token']);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame("KEY-PEM\n", (string) $response->getContent());

            $response = $this->apiKeyRequest('/api/certificate-downloads/'.$requestId.'?file=json', $key['token']);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertStringContainsString('"id": "example.com"', (string) $response->getContent());

            // last_used_at has been stamped and counter incremented once
            // per successful download (archive + crt + key + json).
            $response = $this->request('GET', '/api/api_keys/'.$key['id']);
            self::assertNotNull($this->json($response)['lastUsedAt']);
            self::assertSame(4, $this->json($response)['counter']);
        } finally {
            if (null !== $linkId) {
                $this->request('DELETE', '/api/api_key_certificate_requests/'.$linkId);
            }
            if (null !== $certificateId) {
                $this->request('DELETE', '/api/certificates/'.$certificateId);
            }
            if (null !== $key) {
                $this->request('DELETE', '/api/api_keys/'.$key['id']);
            }
            $this->request('DELETE', $requestIri);
            $this->removeEntity(\App\Entity\AcmeAccount::class, $accountId);
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testDownloadRejectsInvalidOrUnauthorizedKeys(): void
    {
        [$requestIri, $requestId, $organizationIri, $organizationProviderIri, $accountId] = $this->createCertificateRequest();
        $keysToDelete = [];

        try {
            $response = $this->request('POST', '/api/certificates', [
                'certificateRequest' => $requestIri,
                'status' => 'valid',
                'crtContent' => "CRT-PEM\n",
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $certificateId = $this->json($response)['id'];

            // Missing or wrong token.
            $response = $this->apiKeyRequest('/api/certificate-downloads/'.$requestId, null);
            self::assertSame(401, $response->getStatusCode());
            $response = $this->apiKeyRequest('/api/certificate-downloads/'.$requestId, str_repeat('0', 64));
            self::assertSame(401, $response->getStatusCode());

            // Disabled key.
            $disabled = $this->createKey($organizationIri, ['status' => 'disable']);
            $keysToDelete[] = $disabled['id'];
            $this->linkKey($disabled['id'], $requestIri);
            $response = $this->apiKeyRequest('/api/certificate-downloads/'.$requestId, $disabled['token']);
            self::assertSame(401, $response->getStatusCode());

            // Expired key.
            $expired = $this->createKey($organizationIri, ['expiresAt' => '2020-01-01T00:00:00+00:00']);
            $keysToDelete[] = $expired['id'];
            $this->linkKey($expired['id'], $requestIri);
            $response = $this->apiKeyRequest('/api/certificate-downloads/'.$requestId, $expired['token']);
            self::assertSame(401, $response->getStatusCode());

            // Enabled key without a link to this request.
            $unlinked = $this->createKey($organizationIri);
            $keysToDelete[] = $unlinked['id'];
            $response = $this->apiKeyRequest('/api/certificate-downloads/'.$requestId, $unlinked['token']);
            self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());

            // Failed downloads do not increment the counter.
            $response = $this->request('GET', '/api/api_keys/'.$unlinked['id']);
            self::assertSame(0, $this->json($response)['counter']);

            $this->request('DELETE', '/api/certificates/'.$certificateId);
        } finally {
            foreach ($keysToDelete as $keyId) {
                $this->request('DELETE', '/api/api_keys/'.$keyId);
            }
            $this->request('DELETE', $requestIri);
            $this->removeEntity(\App\Entity\AcmeAccount::class, $accountId);
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testDownloadRequiresAValidCertificate(): void
    {
        [$requestIri, $requestId, $organizationIri, $organizationProviderIri, $accountId] = $this->createCertificateRequest();
        $key = null;
        $certificateId = null;

        try {
            $key = $this->createKey($organizationIri);
            $this->linkKey($key['id'], $requestIri);

            $response = $this->request('POST', '/api/certificates', [
                'certificateRequest' => $requestIri,
                'status' => 'revoked',
                'crtContent' => "REVOKED-CRT\n",
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $certificateId = $this->json($response)['id'];

            $response = $this->apiKeyRequest('/api/certificate-downloads/'.$requestId, $key['token']);
            self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        } finally {
            if (null !== $certificateId) {
                $this->request('DELETE', '/api/certificates/'.$certificateId);
            }
            if (null !== $key) {
                $this->request('DELETE', '/api/api_keys/'.$key['id']);
            }
            $this->request('DELETE', $requestIri);
            $this->removeEntity(\App\Entity\AcmeAccount::class, $accountId);
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testLinkRejectsCrossOrganizationRequest(): void
    {
        [$requestIri, , $organizationIri, , $accountId] = $this->createCertificateRequest();
        [$otherRequestIri, , $otherOrganizationIri, $otherOrganizationProviderIri, $otherAccountId] = $this->createCertificateRequest();
        $key = null;

        try {
            $key = $this->createKey($organizationIri);

            $response = $this->request('POST', '/api/api_key_certificate_requests', [
                'apiKey' => '/api/api_keys/'.$key['id'],
                'certificateRequest' => $otherRequestIri,
            ]);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
            self::assertContains('certificateRequest', array_column($this->json($response)['violations'], 'propertyPath'));
        } finally {
            if (null !== $key) {
                $this->request('DELETE', '/api/api_keys/'.$key['id']);
            }
            $this->request('DELETE', $requestIri);
            $this->request('DELETE', $otherRequestIri);
            $this->removeEntity(\App\Entity\AcmeAccount::class, $otherAccountId);
            $this->removeEntity(\App\Entity\AcmeAccount::class, $accountId);
            $this->request('DELETE', $otherOrganizationProviderIri);
            $this->request('DELETE', $otherOrganizationIri);
            $this->request('DELETE', $organizationIri);
        }
    }

    /**
     * @param class-string $entityClass
     */
    private function removeEntity(string $entityClass, int $id): void
    {
        $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
        $entityManager->clear();
        $stored = $entityManager->getRepository($entityClass)->find($id);
        if (null !== $stored) {
            $entityManager->remove($stored);
            $entityManager->flush();
        }
    }

    private function apiKeyRequest(string $uri, ?string $token): Response
    {
        $this->client->request(
            'GET',
            $uri,
            server: [
                'HTTP_ACCEPT' => 'application/json',
                ...($token ? ['HTTP_X_API_KEY' => $token] : []),
            ],
        );

        return $this->client->getResponse();
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function createKey(string $organizationIri, array $overrides = []): array
    {
        $response = $this->request('POST', '/api/api_keys', array_merge([
            'organization' => $organizationIri,
            'name' => 'Test key '.bin2hex(random_bytes(4)),
            'status' => 'enable',
        ], $overrides));
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return $this->json($response);
    }

    private function linkKey(int $keyId, string $requestIri): int
    {
        $response = $this->request('POST', '/api/api_key_certificate_requests', [
            'apiKey' => '/api/api_keys/'.$keyId,
            'certificateRequest' => $requestIri,
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return $this->json($response)['id'];
    }

    /**
     * @return array{0: string, 1: int, 2: string, 3: string, 4: int} request IRI, request id, organization IRI, organization provider IRI, account id
     */
    private function createCertificateRequest(): array
    {
        $organization = $this->createOrganization('ApiKey Cert Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $organizationProvider = $this->createOrganizationProvider($organizationIri, $this->providerIri());
        $organizationProviderIri = '/api/organization_providers/'.$organizationProvider['id'];
        $accountId = $this->persistAcmeAccount((int) $organization['id']);
        $accountIri = '/api/acme_accounts/'.$accountId;

        $response = $this->request('POST', '/api/certificate_requests', [
            'organization' => $organizationIri,
            'organizationProvider' => $organizationProviderIri,
            'account' => $accountIri,
            'domain' => 'download.example.com',
            'sans' => ['www.download.example.com'],
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $requestId = $this->json($response)['id'];

        return ['/api/certificate_requests/'.$requestId, $requestId, $organizationIri, $organizationProviderIri, $accountId];
    }
}
