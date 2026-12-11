<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\AcmeAccount;
use App\Entity\AcmeKeyType;
use App\Entity\AcmeServer;
use App\Entity\CertificateRequest;
use App\Entity\Organization;
use App\Entity\OrganizationProvider;
use App\Message\AcmeAccountCreated;

final class AcmeAccountTest extends ApiTestCase
{
    public function testCollectionFilteredByOrganization(): void
    {
        $organization = $this->createOrganization('Accounts Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];

        $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
        $account = (new AcmeAccount())
            ->setOrganization($entityManager->getRepository(Organization::class)->find($organization['id']))
            ->setKeyType($entityManager->getRepository(AcmeKeyType::class)->findOneBy([]))
            ->setServer($entityManager->getRepository(AcmeServer::class)->findOneBy([]))
            ->setEmail('acme-'.bin2hex(random_bytes(4)).'@example.com')
            ->setAcceptTos(true);
        self::assertNotNull($account->getKeyType());
        self::assertNotNull($account->getServer());
        $entityManager->persist($account);
        $entityManager->flush();
        $accountId = $account->getId();

        try {
            $response = $this->request('GET', '/api/acme_accounts?organization='.$organizationIri);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            $accounts = $this->json($response);
            self::assertSame([$accountId], array_column($accounts, 'id'));
            self::assertSame($organizationIri, $accounts[0]['organization']);
            self::assertSame($account->getEmail(), $accounts[0]['email']);
            self::assertTrue($accounts[0]['acceptTos']);
            self::assertSame(AcmeAccount::STATUS_PENDING, $accounts[0]['status']);
            self::assertStringContainsString('/api/acme_key_types/', $accounts[0]['keyType']);
            self::assertStringContainsString('/api/acme_servers/', $accounts[0]['server']);

            $response = $this->request('GET', '/api/acme_accounts/'.$accountId);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame($account->getEmail(), $this->json($response)['email']);
        } finally {
            $entityManager->clear();
            $stored = $entityManager->getRepository(AcmeAccount::class)->find($accountId);
            if (null !== $stored) {
                $entityManager->remove($stored);
                $entityManager->flush();
            }
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testUnknownAccountReturns404(): void
    {
        self::assertSame(404, $this->request('GET', '/api/acme_accounts/999999')->getStatusCode());
    }

    public function testCreateAccount(): void
    {
        $organization = $this->createOrganization('New Account Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $keyType = $this->json($this->request('GET', '/api/acme_key_types'))[0];
        $server = $this->json($this->request('GET', '/api/acme_servers'))[0];
        $email = 'new-'.bin2hex(random_bytes(4)).'@example.com';

        $response = $this->request('POST', '/api/acme_accounts', [
            'email' => $email,
            'organization' => $organizationIri,
            'keyType' => '/api/acme_key_types/'.$keyType['id'],
            'server' => '/api/acme_servers/'.$server['id'],
            'acceptTos' => true,
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $created = $this->json($response);
        self::assertSame($email, $created['email']);
        self::assertSame($organizationIri, $created['organization']);
        self::assertSame('/api/acme_key_types/'.$keyType['id'], $created['keyType']);
        self::assertSame('/api/acme_servers/'.$server['id'], $created['server']);
        self::assertTrue($created['acceptTos']);
        self::assertSame('pending', $created['status']);

        // The creation is published to the (in-memory, in tests) acme_accounts transport.
        $transport = $this->client->getContainer()->get('messenger.transport.acme_accounts');
        $envelopes = $transport->get();
        self::assertCount(1, $envelopes);
        $message = $envelopes[0]->getMessage();
        self::assertInstanceOf(AcmeAccountCreated::class, $message);
        self::assertSame($created['id'], $message->accountId);

        try {
            $response = $this->request('GET', '/api/acme_accounts?organization='.$organizationIri);
            self::assertContains($created['id'], array_column($this->json($response), 'id'));
        } finally {
            $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
            $entityManager->clear();
            $stored = $entityManager->getRepository(AcmeAccount::class)->find($created['id']);
            if (null !== $stored) {
                $entityManager->remove($stored);
                $entityManager->flush();
            }
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testInvalidAccountIsRejected(): void
    {
        $response = $this->request('POST', '/api/acme_accounts', [
            'email' => 'not-an-email',
            'organization' => '/api/organizations/1',
        ]);
        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $paths = array_column($this->json($response)['violations'], 'propertyPath');
        self::assertContains('email', $paths);
        self::assertContains('server', $paths);
        self::assertContains('keyType', $paths);

        // Nothing is published for a rejected creation.
        $transport = $this->client->getContainer()->get('messenger.transport.acme_accounts');
        self::assertCount(0, $transport->get());
    }

    public function testUnusedAccountIsNotUsedAndCanBeDeleted(): void
    {
        $organization = $this->createOrganization('Deletable Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $accountId = $this->persistAccount((int) $organization['id']);

        try {
            $response = $this->request('GET', '/api/acme_accounts/'.$accountId.'/used');
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame(['used' => false], $this->json($response));

            self::assertSame(204, $this->request('DELETE', '/api/acme_accounts/'.$accountId)->getStatusCode());
            self::assertSame(404, $this->request('GET', '/api/acme_accounts/'.$accountId)->getStatusCode());
        } finally {
            $this->removeEntity(AcmeAccount::class, $accountId);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testAccountUsedByCertificateRequestIsReportedUsed(): void
    {
        $organization = $this->createOrganization('Used Account Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $organizationProvider = $this->createOrganizationProvider($organizationIri, $this->providerIri());
        $accountId = $this->persistAccount((int) $organization['id']);

        $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
        $entityManager->clear();
        $certificateRequest = (new CertificateRequest())
            ->setOrganization($entityManager->getRepository(Organization::class)->find($organization['id']))
            ->setOrganizationProvider($entityManager->getRepository(OrganizationProvider::class)->find($organizationProvider['id']))
            ->setAccount($entityManager->getRepository(AcmeAccount::class)->find($accountId))
            ->setDomain('used-'.bin2hex(random_bytes(4)).'.example.com')
            ->setSans([])
            ->setKeyType('ec256');
        $entityManager->persist($certificateRequest);
        $entityManager->flush();
        $requestId = $certificateRequest->getId();

        try {
            $response = $this->request('GET', '/api/acme_accounts/'.$accountId.'/used');
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame(['used' => true], $this->json($response));
        } finally {
            $this->removeEntity(CertificateRequest::class, (int) $requestId);
            $this->removeEntity(AcmeAccount::class, $accountId);
            $this->request('DELETE', '/api/organization_providers/'.$organizationProvider['id']);
            $this->request('DELETE', $organizationIri);
        }
    }

    private function persistAccount(int $organizationId): int
    {
        $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
        $entityManager->clear();
        $account = (new AcmeAccount())
            ->setOrganization($entityManager->getRepository(Organization::class)->find($organizationId))
            ->setKeyType($entityManager->getRepository(AcmeKeyType::class)->findOneBy([]))
            ->setServer($entityManager->getRepository(AcmeServer::class)->findOneBy([]))
            ->setEmail('delete-'.bin2hex(random_bytes(4)).'@example.com')
            ->setAcceptTos(true);
        $entityManager->persist($account);
        $entityManager->flush();

        return (int) $account->getId();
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
}
