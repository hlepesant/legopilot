<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Message\CertificateRequestDeletionRequested;
use App\Message\CertificateRevocationRequested;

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

    public function testMultipleCertificatesPerRequest(): void
    {
        [$requestIri, $organizationIri, $organizationProviderIri] = $this->createCertificateRequest();

        $response = $this->request('POST', '/api/certificates', ['certificateRequest' => $requestIri]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $first = $this->json($response);

        try {
            // Renewals append new rows instead of replacing the previous
            // certificate: several certificates per request are allowed.
            $response = $this->request('POST', '/api/certificates', ['certificateRequest' => $requestIri]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $second = $this->json($response);

            $response = $this->request('GET', '/api/certificates?certificateRequest='.urlencode($requestIri));
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            $ids = array_column($this->json($response), 'id');
            self::assertContains($first['id'], $ids);
            self::assertContains($second['id'], $ids);
        } finally {
            $this->request('DELETE', '/api/certificates/'.$first['id']);
            $this->request('DELETE', $requestIri);
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testDownloadCertificateFiles(): void
    {
        [$requestIri, $organizationIri, $organizationProviderIri] = $this->createCertificateRequest();

        $response = $this->request('POST', '/api/certificates', [
            'certificateRequest' => $requestIri,
            'storagePath' => '/app/.lego/certificates/example.com.crt',
            'crtContent' => "CRT-PEM\n",
            'issuerCrtContent' => "ISSUER-PEM\n",
            'keyContent' => "KEY-PEM\n",
            'jsonContent' => ['id' => 'example.com'],
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $certificate = $this->json($response);

        try {
            // The private key content is stored but never exposed by the API.
            self::assertArrayNotHasKey('keyContent', $certificate);
            self::assertSame("CRT-PEM\n", $certificate['crtContent']);

            $response = $this->request('GET', '/api/certificates/'.$certificate['id'].'/download/crt');
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame("CRT-PEM\n", (string) $response->getContent());
            self::assertStringContainsString('filename=example.com.crt', (string) $response->headers->get('Content-Disposition'));

            $response = $this->request('GET', '/api/certificates/'.$certificate['id'].'/download/issuer-crt');
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame("ISSUER-PEM\n", (string) $response->getContent());
            self::assertStringContainsString('filename=example.com.issuer.crt', (string) $response->headers->get('Content-Disposition'));

            $response = $this->request('GET', '/api/certificates/'.$certificate['id'].'/download/key');
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame("KEY-PEM\n", (string) $response->getContent());
            self::assertStringContainsString('filename=example.com.key', (string) $response->headers->get('Content-Disposition'));

            $response = $this->request('GET', '/api/certificates/'.$certificate['id'].'/download/pem');
            self::assertSame(404, $response->getStatusCode());

            // A certificate without stored issuer/key contents: 409.
            $response = $this->request('POST', '/api/certificates', [
                'certificateRequest' => $requestIri,
                'crtContent' => "OTHER-CRT\n",
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $bare = $this->json($response);
            try {
                $response = $this->request('GET', '/api/certificates/'.$bare['id'].'/download/key');
                self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());
                $response = $this->request('GET', '/api/certificates/'.$bare['id'].'/download/issuer-crt');
                self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());
            } finally {
                $this->request('DELETE', '/api/certificates/'.$bare['id']);
            }
        } finally {
            $this->request('DELETE', '/api/certificates/'.$certificate['id']);
            $this->request('DELETE', $requestIri);
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testDownloadArchive(): void
    {
        [$requestIri, $organizationIri, $organizationProviderIri] = $this->createCertificateRequest();

        $response = $this->request('POST', '/api/certificates', [
            'certificateRequest' => $requestIri,
            'status' => 'valid',
            'storagePath' => '/app/.lego/certificates/example.com.crt',
            'crtContent' => "CRT-PEM\n",
            'issuerCrtContent' => "ISSUER-PEM\n",
            'keyContent' => "KEY-PEM\n",
            'jsonContent' => ['id' => 'example.com', 'domains' => ['example.com']],
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $certificate = $this->json($response);

        try {
            $response = $this->request('GET', '/api/certificates/'.$certificate['id'].'/download-archive');
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertStringContainsString('application/zip', (string) $response->headers->get('Content-Type'));
            self::assertStringContainsString('filename=example.com.zip', (string) $response->headers->get('Content-Disposition'));

            $zip = (string) $response->getContent();
            self::assertStringStartsWith("PK\x03\x04", $zip);
            foreach (['example.com.crt', 'example.com.issuer.crt', 'example.com.key', 'example.com.json'] as $entry) {
                self::assertStringContainsString($entry, $zip);
            }
            self::assertStringContainsString("CRT-PEM\n", $zip);
            self::assertStringContainsString("ISSUER-PEM\n", $zip);
            self::assertStringContainsString("KEY-PEM\n", $zip);
            self::assertStringContainsString('"id": "example.com"', $zip);

            // A certificate without any stored content cannot be archived.
            $response = $this->request('POST', '/api/certificates', ['certificateRequest' => $requestIri]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $bare = $this->json($response);
            try {
                $response = $this->request('GET', '/api/certificates/'.$bare['id'].'/download-archive');
                self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());
            } finally {
                $this->request('DELETE', '/api/certificates/'.$bare['id']);
            }
        } finally {
            $this->request('DELETE', '/api/certificates/'.$certificate['id']);
            $this->request('DELETE', $requestIri);
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testRevokeQueuesRevocation(): void
    {
        [$requestIri, $organizationIri, $organizationProviderIri] = $this->createCertificateRequest();

        $response = $this->request('POST', '/api/certificates', ['certificateRequest' => $requestIri, 'status' => 'valid']);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $certificate = $this->json($response);

        try {
            $response = $this->request('POST', '/api/certificates/'.$certificate['id'].'/revoke');
            self::assertSame(202, $response->getStatusCode(), (string) $response->getContent());
            $queued = $this->json($response);
            self::assertSame('revocation-queued', $queued['status']);
            self::assertSame($certificate['id'], $queued['certificateId']);

            // The revocation itself is asynchronous (Celery worker): the
            // certificate is still valid until lego revoked it at the CA.
            $transport = $this->client->getContainer()->get('messenger.transport.acme_certificates_to_revoke');
            $envelopes = $transport->get();
            self::assertCount(1, $envelopes);
            $message = $envelopes[0]->getMessage();
            self::assertInstanceOf(CertificateRevocationRequested::class, $message);
            self::assertSame($certificate['id'], $message->certificateId);

            $response = $this->request('GET', '/api/certificates/'.$certificate['id']);
            self::assertSame('valid', $this->json($response)['status']);

            // An already revoked certificate cannot be queued again.
            $this->request('PATCH', '/api/certificates/'.$certificate['id'], ['status' => 'revoked']);
            $response = $this->request('POST', '/api/certificates/'.$certificate['id'].'/revoke');
            self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());

            $response = $this->request('POST', '/api/certificates/999999/revoke');
            self::assertSame(404, $response->getStatusCode());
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

        // The certificate is still valid: deletion is queued for the
        // worker (revoke first, then delete) and nothing is removed yet.
        self::assertSame(204, $this->request('DELETE', $requestIri)->getStatusCode());
        $transport = $this->client->getContainer()->get('messenger.transport.acme_certificate_requests_to_delete');
        $envelopes = $transport->get();
        self::assertCount(1, $envelopes);
        self::assertInstanceOf(CertificateRequestDeletionRequested::class, $envelopes[0]->getMessage());
        self::assertSame(200, $this->request('GET', $certificateIri)->getStatusCode());
        $response = $this->request('GET', $requestIri);
        self::assertSame('processing', $this->json($response)['status']);

        // Once no valid certificate remains, deletion is immediate.
        $this->request('PATCH', $certificateIri, ['status' => 'revoked']);
        self::assertSame(204, $this->request('DELETE', $requestIri)->getStatusCode());
        self::assertSame(404, $this->request('GET', $certificateIri)->getStatusCode());
        self::assertSame(404, $this->request('GET', $requestIri)->getStatusCode());

        $this->request('DELETE', $organizationProviderIri);
        $this->request('DELETE', $organizationIri);
    }

    public function testDeletingTheRequestDeletesAllItsCertificates(): void
    {
        [$requestIri, $organizationIri, $organizationProviderIri] = $this->createCertificateRequest();

        $certificateIds = [];
        foreach (['valid', 'revoked'] as $status) {
            $response = $this->request('POST', '/api/certificates', [
                'certificateRequest' => $requestIri,
                'status' => $status,
                'crtContent' => "CRT-{$status}\n",
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $certificateIds[] = $this->json($response)['id'];
        }
        self::assertCount(2, $certificateIds);

        // One certificate is valid: the deletion is queued (revoke
        // first) and both certificates are still present.
        self::assertSame(204, $this->request('DELETE', $requestIri)->getStatusCode());
        $transport = $this->client->getContainer()->get('messenger.transport.acme_certificate_requests_to_delete');
        self::assertCount(1, $transport->get());
        foreach ($certificateIds as $certificateId) {
            self::assertSame(200, $this->request('GET', '/api/certificates/'.$certificateId)->getStatusCode());
        }

        // Simulate the worker: revoke the valid one, then the deletion
        // proceeds immediately and removes every child certificate.
        $this->request('PATCH', '/api/certificates/'.$certificateIds[0], ['status' => 'revoked']);
        self::assertSame(204, $this->request('DELETE', $requestIri)->getStatusCode());
        foreach ($certificateIds as $certificateId) {
            self::assertSame(404, $this->request('GET', '/api/certificates/'.$certificateId)->getStatusCode());
        }
        $response = $this->request('GET', '/api/certificates?certificateRequest='.urlencode($requestIri));
        self::assertSame([], $this->json($response));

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
        // Persisted directly, as the Python consumer inserts the row after
        // processing the queued registration request (POST no longer does).
        $accountId = $this->persistAcmeAccount((int) $organization['id']);
        $accountIri = '/api/acme_accounts/'.$accountId;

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
