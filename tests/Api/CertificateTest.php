<?php

declare(strict_types=1);

namespace App\Tests\Api;

final class CertificateTest extends ApiTestCase
{
    public function testCrudLifecycle(): void
    {
        [$requestIri, $organizationIri, $organizationProviderIri] = $this->createCertificateRequest();

        $response = $this->request('POST', '/api/certificates', [
            'certificateRequest' => $requestIri,
            'status' => 'valid',
            'storagePath' => '/certs/example.com',
            'issuedAt' => '2026-12-07T10:00:00+00:00',
            'expiresAt' => '2027-03-07T10:00:00+00:00',
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $certificate = $this->json($response);
        $certificateIri = '/api/certificates/'.$certificate['id'];

        try {
            self::assertSame('valid', $certificate['status']);
            // The request is embedded in the certificate representation.
            self::assertSame('example.com', $certificate['certificateRequest']['domain']);
            self::assertSame(['www.example.com'], $certificate['certificateRequest']['sans']);
            self::assertSame($requestIri, '/api/certificate_requests/'.$certificate['certificateRequest']['id']);

            $response = $this->request('GET', $certificateIri);
            self::assertSame(200, $response->getStatusCode());

            $response = $this->request('PATCH', $certificateIri, ['status' => 'expired']);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame('expired', $this->json($response)['status']);

            $response = $this->request('GET', '/api/certificates?status=expired');
            self::assertSame(200, $response->getStatusCode());
            self::assertContains($certificate['id'], array_column($this->json($response), 'id'));

            $response = $this->request('GET', '/api/certificates?certificateRequest='.urlencode($requestIri));
            self::assertSame(200, $response->getStatusCode());
            self::assertSame([$certificate['id']], array_column($this->json($response), 'id'));
        } finally {
            $this->request('DELETE', $certificateIri);
            $this->request('DELETE', $requestIri);
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
        }

        self::assertSame(404, $this->request('GET', $certificateIri)->getStatusCode());
    }

    public function testOneCertificatePerRequest(): void
    {
        [$requestIri, $organizationIri, $organizationProviderIri] = $this->createCertificateRequest();

        $response = $this->request('POST', '/api/certificates', ['certificateRequest' => $requestIri]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $certificate = $this->json($response);

        try {
            $response = $this->request('POST', '/api/certificates', ['certificateRequest' => $requestIri]);
            self::assertSame(422, $response->getStatusCode());
        } finally {
            $this->request('DELETE', '/api/certificates/'.$certificate['id']);
            $this->request('DELETE', $requestIri);
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testExpirationBeforeIssueDateIsRejected(): void
    {
        [$requestIri, $organizationIri, $organizationProviderIri] = $this->createCertificateRequest();

        try {
            $response = $this->request('POST', '/api/certificates', [
                'certificateRequest' => $requestIri,
                'issuedAt' => '2026-12-07T10:00:00+00:00',
                'expiresAt' => '2026-12-01T10:00:00+00:00',
            ]);
            self::assertSame(422, $response->getStatusCode());
        } finally {
            $this->request('DELETE', $requestIri);
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testDeletingTheRequestDeletesItsCertificate(): void
    {
        [$requestIri, $organizationIri, $organizationProviderIri] = $this->createCertificateRequest();
        $response = $this->request('POST', '/api/certificates', ['certificateRequest' => $requestIri]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $certificateIri = '/api/certificates/'.$this->json($response)['id'];

        self::assertSame(204, $this->request('DELETE', $requestIri)->getStatusCode());
        self::assertSame(404, $this->request('GET', $certificateIri)->getStatusCode());

        $this->request('DELETE', $organizationProviderIri);
        $this->request('DELETE', $organizationIri);
    }

    /**
     * @return array{0: string, 1: string, 2: string} request IRI, organization IRI, organization provider IRI
     */
    private function createCertificateRequest(): array
    {
        $organization = $this->createOrganization('Certificate Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $organizationProvider = $this->createOrganizationProvider($organizationIri, $this->providerIri());
        $organizationProviderIri = '/api/organization_providers/'.$organizationProvider['id'];
        $keyType = $this->json($this->request('GET', '/api/acme_key_types'))[0];
        $server = $this->json($this->request('GET', '/api/acme_servers'))[0];
        $accountResponse = $this->request('POST', '/api/acme_accounts', [
            'email' => 'cert-'.bin2hex(random_bytes(4)).'@example.com',
            'organization' => $organizationIri,
            'keyType' => '/api/acme_key_types/'.$keyType['id'],
            'server' => '/api/acme_servers/'.$server['id'],
            'acceptTos' => true,
        ]);
        self::assertSame(201, $accountResponse->getStatusCode(), (string) $accountResponse->getContent());
        $accountIri = '/api/acme_accounts/'.$this->json($accountResponse)['id'];

        $response = $this->request('POST', '/api/certificate_requests', [
            'organization' => $organizationIri,
            'organizationProvider' => $organizationProviderIri,
            'account' => $accountIri,
            'domain' => 'example.com',
            'sans' => ['www.example.com'],
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return ['/api/certificate_requests/'.$this->json($response)['id'], $organizationIri, $organizationProviderIri];
    }
}
