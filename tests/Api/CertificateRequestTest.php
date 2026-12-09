<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Message\CertificateRequestCreated;

final class CertificateRequestTest extends ApiTestCase
{
    public function testCrudLifecycle(): void
    {
        [$organizationIri, $organizationProviderIri] = $this->createContext();

        $response = $this->request('POST', '/api/certificate_requests', [
            'organization' => $organizationIri,
            'organizationProvider' => $organizationProviderIri,
            'domain' => 'example.com',
            'sans' => ['www.example.com', '*.example.com'],
            'acmeEmail' => 'admin@example.com',
            'keyType' => 'ec256',
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $request = $this->json($response);
        $requestIri = '/api/certificate_requests/'.$request['id'];

        // The creation is published to the (in-memory, in tests) Messenger transport.
        $transport = $this->client->getContainer()->get('messenger.transport.async');
        $envelopes = $transport->get();
        self::assertCount(1, $envelopes);
        $message = $envelopes[0]->getMessage();
        self::assertInstanceOf(CertificateRequestCreated::class, $message);
        self::assertSame($request['id'], $message->requestId);
        self::assertSame('example.com', $message->domain);
        self::assertSame(['www.example.com', '*.example.com'], $message->sans);
        self::assertSame('admin@example.com', $message->acmeEmail);
        self::assertSame('ec256', $message->keyType);

        try {
            self::assertSame('example.com', $request['domain']);
            self::assertSame(['www.example.com', '*.example.com'], $request['sans']);
            self::assertSame('pending', $request['status']);
            self::assertSame($organizationIri, $request['organization']);
            self::assertSame($organizationProviderIri, $request['organizationProvider']);

            $response = $this->request('GET', $requestIri);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame(['www.example.com', '*.example.com'], $this->json($response)['sans']);

            $response = $this->request('PATCH', $requestIri, ['status' => 'valid']);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame('valid', $this->json($response)['status']);
            // Only creation is published.
            self::assertCount(0, $transport->get());

            $response = $this->request('GET', '/api/certificate_requests?organization='.urlencode($organizationIri));
            self::assertSame(200, $response->getStatusCode());
            self::assertSame([$request['id']], array_column($this->json($response), 'id'));

            $response = $this->request('GET', '/api/certificate_requests?domain=example');
            self::assertSame(200, $response->getStatusCode());
            self::assertContains($request['id'], array_column($this->json($response), 'id'));
        } finally {
            $this->request('DELETE', $requestIri);
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
        }

        self::assertSame(404, $this->request('GET', $requestIri)->getStatusCode());
    }

    public function testInvalidStatusIsRejected(): void
    {
        [$organizationIri, $organizationProviderIri] = $this->createContext();

        try {
            $response = $this->request('POST', '/api/certificate_requests', [
                'organization' => $organizationIri,
                'organizationProvider' => $organizationProviderIri,
                'domain' => 'status.example.com',
                'acmeEmail' => 'admin@example.com',
                'status' => 'expired',
            ]);
            self::assertSame(422, $response->getStatusCode());
        } finally {
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testUppercaseDomainIsRejected(): void
    {
        [$organizationIri, $organizationProviderIri] = $this->createContext();

        try {
            $response = $this->request('POST', '/api/certificate_requests', [
                'organization' => $organizationIri,
                'organizationProvider' => $organizationProviderIri,
                'domain' => 'Example.COM',
                'acmeEmail' => 'admin@example.com',
            ]);
            self::assertSame(422, $response->getStatusCode());
        } finally {
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testOrganizationProviderMustBelongToTheOrganization(): void
    {
        [$organizationIri, $organizationProviderIri] = $this->createContext();
        $otherOrganization = $this->createOrganization('Other Request Org '.bin2hex(random_bytes(4)));
        $otherOrganizationIri = '/api/organizations/'.$otherOrganization['id'];

        try {
            $response = $this->request('POST', '/api/certificate_requests', [
                'organization' => $otherOrganizationIri,
                'organizationProvider' => $organizationProviderIri,
                'domain' => 'mismatch.example.com',
                'acmeEmail' => 'admin@example.com',
            ]);
            self::assertSame(422, $response->getStatusCode());
        } finally {
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
            $this->request('DELETE', $otherOrganizationIri);
        }
    }

    /**
     * @return array{0: string, 1: string} organization IRI, organization provider IRI
     */
    private function createContext(): array
    {
        $organization = $this->createOrganization('Request Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $organizationProvider = $this->createOrganizationProvider($organizationIri, $this->providerIri());

        return [$organizationIri, '/api/organization_providers/'.$organizationProvider['id']];
    }
}
