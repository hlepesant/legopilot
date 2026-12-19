<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\AcmeAccount;
use App\Message\CertificateRenewalRequested;
use App\Message\CertificateRequestCreated;

final class CertificateRequestTest extends ApiTestCase
{
    public function testCrudLifecycle(): void
    {
        [$organizationIri, $organizationProviderIri, $accountIri, $accountId] = $this->createContext();

        $response = $this->request('POST', '/api/certificate_requests', [
            'organization' => $organizationIri,
            'organizationProvider' => $organizationProviderIri,
            'account' => $accountIri,
            'domain' => 'example.com',
            'sans' => ['www.example.com', '*.example.com'],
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
        self::assertSame('ec256', $message->keyType);

        try {
            self::assertSame('example.com', $request['domain']);
            self::assertSame(['www.example.com', '*.example.com'], $request['sans']);
            self::assertSame('pending', $request['status']);
            self::assertSame($organizationIri, $request['organization']);
            self::assertSame($organizationProviderIri, $request['organizationProvider']);
            self::assertSame($accountIri, $request['account']);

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
            $this->removeAccount($accountId);
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
        }

        self::assertSame(404, $this->request('GET', $requestIri)->getStatusCode());
    }

    public function testInvalidStatusIsRejected(): void
    {
        [$organizationIri, $organizationProviderIri, $accountIri, $accountId] = $this->createContext();

        try {
            $response = $this->request('POST', '/api/certificate_requests', [
                'organization' => $organizationIri,
                'organizationProvider' => $organizationProviderIri,
                'account' => $accountIri,
                'domain' => 'status.example.com',
                    'status' => 'expired',
            ]);
            self::assertSame(422, $response->getStatusCode());
        } finally {
            $this->removeAccount($accountId);
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testUppercaseDomainIsRejected(): void
    {
        [$organizationIri, $organizationProviderIri, $accountIri, $accountId] = $this->createContext();

        try {
            $response = $this->request('POST', '/api/certificate_requests', [
                'organization' => $organizationIri,
                'organizationProvider' => $organizationProviderIri,
                'account' => $accountIri,
                'domain' => 'Example.COM',
                ]);
            self::assertSame(422, $response->getStatusCode());
        } finally {
            $this->removeAccount($accountId);
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testOrganizationProviderMustBelongToTheOrganization(): void
    {
        [$organizationIri, $organizationProviderIri, , $accountId] = $this->createContext();
        $otherOrganization = $this->createOrganization('Other Request Org '.bin2hex(random_bytes(4)));
        $otherOrganizationIri = '/api/organizations/'.$otherOrganization['id'];
        $otherAccount = $this->createAccount($otherOrganizationIri);

        try {
            $response = $this->request('POST', '/api/certificate_requests', [
                'organization' => $otherOrganizationIri,
                'organizationProvider' => $organizationProviderIri,
                'account' => '/api/acme_accounts/'.$otherAccount['id'],
                'domain' => 'mismatch.example.com',
                ]);
            self::assertSame(422, $response->getStatusCode());
        } finally {
            $this->removeAccount($otherAccount['id']);
            $this->removeAccount($accountId);
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
            $this->request('DELETE', $otherOrganizationIri);
        }
    }

    public function testCreateRequestWithAccount(): void
    {
        [$organizationIri, $organizationProviderIri, $accountIri, $accountId] = $this->createContext();
        $requestId = null;

        try {
            $response = $this->request('POST', '/api/certificate_requests', [
                'organization' => $organizationIri,
                'organizationProvider' => $organizationProviderIri,
                'account' => $accountIri,
                'domain' => 'with-account.example.com',
                'sans' => [],
                    'keyType' => 'ec256',
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $requestId = $this->json($response)['id'];
            self::assertSame($accountIri, $this->json($response)['account']);

            $response = $this->request('GET', '/api/certificate_requests/'.$requestId);
            self::assertSame($accountIri, $this->json($response)['account']);
        } finally {
            if (null !== $requestId) {
                $this->request('DELETE', '/api/certificate_requests/'.$requestId);
            }
            $this->removeAccount($accountId);
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testRenewQueuesRenewal(): void
    {
        [$organizationIri, $organizationProviderIri, $accountIri, $accountId] = $this->createContext();
        [$otherOrganizationIri, $otherOrganizationProviderIri, $otherAccountIri, $otherAccountId] = $this->createContext();
        $requestId = null;
        $bareRequestId = null;
        $certificateId = null;

        try {
            $response = $this->request('POST', '/api/certificate_requests', [
                'organization' => $organizationIri,
                'organizationProvider' => $organizationProviderIri,
                'account' => $accountIri,
                'domain' => 'renew.example.com',
                'sans' => [],
                'keyType' => 'ec256',
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $requestId = $this->json($response)['id'];

            // A request without any certificate cannot be renewed.
            $response = $this->request('POST', '/api/certificate_requests', [
                'organization' => $otherOrganizationIri,
                'organizationProvider' => $otherOrganizationProviderIri,
                'account' => $otherAccountIri,
                'domain' => 'bare-renew.example.com',
                'sans' => [],
                'keyType' => 'ec256',
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $bareRequestId = $this->json($response)['id'];
            $response = $this->request('POST', '/api/certificate_requests/'.$bareRequestId.'/renew');
            self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());

            $response = $this->request('POST', '/api/certificates', [
                'certificateRequest' => '/api/certificate_requests/'.$requestId,
                'status' => 'valid',
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $certificateId = $this->json($response)['id'];

            // Drain the creation message published above.
            $this->client->getContainer()->get('messenger.transport.async')->get();

            $response = $this->request('POST', '/api/certificate_requests/'.$requestId.'/renew');
            self::assertSame(202, $response->getStatusCode(), (string) $response->getContent());
            $queued = $this->json($response);
            self::assertSame('renewal-queued', $queued['status']);
            self::assertSame($requestId, $queued['certificateRequestId']);

            $transport = $this->client->getContainer()->get('messenger.transport.acme_certificates_to_renew');
            $envelopes = $transport->get();
            self::assertCount(1, $envelopes);
            $message = $envelopes[0]->getMessage();
            self::assertInstanceOf(CertificateRenewalRequested::class, $message);
            self::assertSame($requestId, $message->requestId);
            self::assertNotSame('', $message->requestedAt);

            // The request is marked processing until the worker reports.
            $response = $this->request('GET', '/api/certificate_requests/'.$requestId);
            self::assertSame('processing', $this->json($response)['status']);

            $response = $this->request('POST', '/api/certificate_requests/'.$requestId.'/renew');
            self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());

            $response = $this->request('POST', '/api/certificate_requests/999999/renew');
            self::assertSame(404, $response->getStatusCode());
        } finally {
            if (null !== $certificateId) {
                $this->request('DELETE', '/api/certificates/'.$certificateId);
            }
            if (null !== $requestId) {
                $this->request('DELETE', '/api/certificate_requests/'.$requestId);
            }
            if (null !== $bareRequestId) {
                $this->request('DELETE', '/api/certificate_requests/'.$bareRequestId);
            }
            $this->removeAccount($otherAccountId);
            $this->removeAccount($accountId);
            $this->request('DELETE', $otherOrganizationProviderIri);
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $otherOrganizationIri);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testAccountIsRequired(): void
    {
        [$organizationIri, $organizationProviderIri, , $accountId] = $this->createContext();

        try {
            $response = $this->request('POST', '/api/certificate_requests', [
                'organization' => $organizationIri,
                'organizationProvider' => $organizationProviderIri,
                'domain' => 'no-account.example.com',
                'sans' => [],
                    'keyType' => 'ec256',
            ]);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
            self::assertContains('account', array_column($this->json($response)['violations'], 'propertyPath'));
        } finally {
            $this->removeAccount($accountId);
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testAccountMustBelongToTheOrganization(): void
    {
        [$organizationIri, $organizationProviderIri, , $contextAccountId] = $this->createContext();
        $otherOrganization = $this->createOrganization('Other Account Org '.bin2hex(random_bytes(4)));
        $otherOrganizationIri = '/api/organizations/'.$otherOrganization['id'];
        $account = $this->createAccount($otherOrganizationIri);

        try {
            $response = $this->request('POST', '/api/certificate_requests', [
                'organization' => $organizationIri,
                'organizationProvider' => $organizationProviderIri,
                'account' => '/api/acme_accounts/'.$account['id'],
                'domain' => 'wrong-account.example.com',
                'sans' => [],
                    'keyType' => 'ec256',
            ]);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
            $paths = array_column($this->json($response)['violations'], 'propertyPath');
            self::assertContains('account', $paths);
        } finally {
            $this->removeAccount($account['id']);
            $this->removeAccount($contextAccountId);
            $this->request('DELETE', $otherOrganizationIri);
            $this->request('DELETE', $organizationProviderIri);
            $this->request('DELETE', $organizationIri);
        }
    }

    /**
     * @return array{id: int} the created ACME account payload
     */
    private function createAccount(string $organizationIri): array
    {
        // POST /api/acme_accounts only queues the form data nowadays; a
        // certificate request needs a persisted account, as inserted by
        // the Python consumer once it has processed the queue message.
        $organizationId = (int) substr($organizationIri, strrpos($organizationIri, '/') + 1);

        return ['id' => $this->persistAcmeAccount($organizationId)];
    }

    private function removeAccount(int $accountId): void
    {
        $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
        $entityManager->clear();
        $stored = $entityManager->getRepository(AcmeAccount::class)->find($accountId);
        if (null !== $stored) {
            $entityManager->remove($stored);
            $entityManager->flush();
        }
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: int} organization IRI, organization provider IRI, account IRI, account id
     */
    private function createContext(): array
    {
        $organization = $this->createOrganization('Request Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $organizationProvider = $this->createOrganizationProvider($organizationIri, $this->providerIri());
        $account = $this->createAccount($organizationIri);

        return [
            $organizationIri,
            '/api/organization_providers/'.$organizationProvider['id'],
            '/api/acme_accounts/'.$account['id'],
            $account['id'],
        ];
    }
}
