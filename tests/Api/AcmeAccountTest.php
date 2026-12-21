<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\AcmeAccount;
use App\Entity\AcmeKeyType;
use App\Entity\AcmeServer;
use App\Entity\CertificateRequest;
use App\Entity\Organization;
use App\Entity\OrganizationProvider;
use App\Message\AcmeAccountRegistrationRequested;
use App\Message\AcmeAccountImportRequested;
use App\Message\AcmeAccountKeyRolloverRequested;
use App\Message\AcmeAccountRecoveryRequested;
use App\Message\AcmeAccountToDelete;
use App\Message\AcmeAccountUnregistrationRequested;
use App\Queue\PendingAcmeAccountReader;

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
            ->setAcceptTos(true)
            ->setAccountJson(['accountUri' => 'https://example.invalid/acct/1', 'nested' => ['a' => 1]])
            ->setAccountKey('test-account-key-material');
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
            // account_json/account_key are stored but deliberately not exposed by the API.
            self::assertArrayNotHasKey('account_json', $this->json($response));
            self::assertArrayNotHasKey('accountJson', $this->json($response));
            self::assertArrayNotHasKey('account_key', $this->json($response));
            self::assertArrayNotHasKey('accountKey', $this->json($response));

            $entityManager->clear();
            $reloaded = $entityManager->getRepository(AcmeAccount::class)->find($accountId);
            self::assertSame(
                ['accountUri' => 'https://example.invalid/acct/1', 'nested' => ['a' => 1]],
                $reloaded?->getAccountJson(),
            );
            self::assertSame('test-account-key-material', $reloaded?->getAccountKey());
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

    public function testDownloadReadyAccountReturnsZipWithAccountJsonAndKey(): void
    {
        $organization = $this->createOrganization('Download Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $email = 'download-'.bin2hex(random_bytes(4)).'@example.com';
        $accountJson = ['accountUri' => 'https://example.invalid/acct/1', 'nested' => ['a' => 1]];
        $accountKey = "-----BEGIN EC PRIVATE KEY-----\ntest-key-material\n-----END EC PRIVATE KEY-----\n";
        $accountId = $this->persistAccount((int) $organization['id'], $email, AcmeAccount::STATUS_READY, $accountJson, $accountKey);

        try {
            $response = $this->request('GET', '/api/acme_accounts/'.$accountId.'/download');
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertStringContainsString('application/zip', (string) $response->headers->get('Content-Type'));
            self::assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
            self::assertStringContainsString($email.'.zip', (string) $response->headers->get('Content-Disposition'));

            $entries = $this->unzipStored((string) $response->getContent());
            self::assertSame(['account.json', $email.'.key'], array_keys($entries));
            self::assertSame($accountJson, json_decode($entries['account.json'], true, 512, \JSON_THROW_ON_ERROR));
            self::assertSame($accountKey, $entries[$email.'.key']);
        } finally {
            $this->removeEntity(AcmeAccount::class, $accountId);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testDownloadIsRejectedForNonReadyOrIncompleteAccount(): void
    {
        $organization = $this->createOrganization('Download Reject Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $suffix = bin2hex(random_bytes(4));
        $pendingId = $this->persistAccount((int) $organization['id'], 'pending-'.$suffix.'@example.com', AcmeAccount::STATUS_PENDING, ['a' => 1], 'some-key');
        $incompleteId = $this->persistAccount((int) $organization['id'], 'incomplete-'.$suffix.'@example.com', AcmeAccount::STATUS_READY, null, null);

        try {
            $response = $this->request('GET', '/api/acme_accounts/'.$pendingId.'/download');
            self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());

            $response = $this->request('GET', '/api/acme_accounts/'.$incompleteId.'/download');
            self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());

            $response = $this->request('GET', '/api/acme_accounts/999999/download');
            self::assertSame(404, $response->getStatusCode(), (string) $response->getContent());
        } finally {
            $this->removeEntity(AcmeAccount::class, $pendingId);
            $this->removeEntity(AcmeAccount::class, $incompleteId);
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
            // The first seeded server (actalis) requires EAB credentials.
            'eabKid' => 'kid-test',
            'eabHmac' => 'hmac-test',
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $created = $this->json($response);
        self::assertSame($email, $created['email']);
        self::assertSame($organizationIri, $created['organization']);
        self::assertSame('/api/acme_key_types/'.$keyType['id'], $created['keyType']);
        self::assertSame('/api/acme_servers/'.$server['id'], $created['server']);
        self::assertTrue($created['acceptTos']);
        self::assertSame('pending', $created['status']);
        // Nothing is persisted: there is no database id yet. The row will be
        // inserted later by the Python consumer processing the queue message.
        self::assertNull($created['id'] ?? null);

        try {
            $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
            self::assertNull(
                $entityManager->getRepository(AcmeAccount::class)->findOneBy(['email' => $email]),
                'The account form must not be written to the database.',
            );

            // The form data is published to the (in-memory, in tests) acme_accounts transport.
            $transport = $this->client->getContainer()->get('messenger.transport.acme_accounts');
            $envelopes = $transport->get();
            self::assertCount(1, $envelopes);
            $message = $envelopes[0]->getMessage();
            self::assertInstanceOf(AcmeAccountRegistrationRequested::class, $message);
            self::assertSame((int) $organization['id'], $message->organizationId);
            self::assertSame((int) $keyType['id'], $message->keyTypeId);
            self::assertSame((int) $server['id'], $message->serverId);
            self::assertSame($email, $message->email);
            self::assertTrue($message->acceptTos);

            // And the collection (read from the table) does not contain it yet.
            $response = $this->request('GET', '/api/acme_accounts?organization='.$organizationIri);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertNotContains($email, array_column($this->json($response), 'email'));
        } finally {
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testPendingQueueReaderListsQueuedAccount(): void
    {
        $organization = $this->createOrganization('Pending Account Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $keyType = $this->json($this->request('GET', '/api/acme_key_types'))[0];
        $server = $this->json($this->request('GET', '/api/acme_servers'))[0];
        $email = 'pending-'.bin2hex(random_bytes(4)).'@example.com';

        try {
            $response = $this->request('POST', '/api/acme_accounts', [
                'email' => $email,
                'organization' => $organizationIri,
                'keyType' => '/api/acme_key_types/'.$keyType['id'],
                'server' => '/api/acme_servers/'.$server['id'],
                'acceptTos' => true,
                'eabKid' => 'kid-test',
                'eabHmac' => 'hmac-test',
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

            // Read through the reader directly: the in-memory transport is
            // reset between HTTP requests in tests, so a second request
            // would no longer see the queued message.
            $pending = $this->client->getContainer()->get(PendingAcmeAccountReader::class)->read();
            self::assertCount(1, $pending);
            self::assertNull($pending[0]['id']);
            self::assertSame($email, $pending[0]['email']);
            self::assertSame($organizationIri, $pending[0]['organization']);
            self::assertSame('/api/acme_servers/'.$server['id'], $pending[0]['server']);
            self::assertSame('/api/acme_key_types/'.$keyType['id'], $pending[0]['keyType']);
            self::assertTrue($pending[0]['acceptTos']);
            self::assertSame('pending', $pending[0]['status']);
            self::assertNull($pending[0]['createdAt']);
            self::assertTrue($pending[0]['pendingInQueue']);
        } finally {
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testPendingQueueEndpointRespondsEmptyWhenQueueIsEmpty(): void
    {
        $response = $this->request('GET', '/api/pending_acme_accounts');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([], $this->json($response));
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
        $accountId = $this->persistAcmeAccount((int) $organization['id']);

        try {
            $response = $this->request('GET', '/api/acme_accounts/'.$accountId.'/used');
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame(['used' => false], $this->json($response));

            self::assertSame(204, $this->request('DELETE', '/api/acme_accounts/'.$accountId)->getStatusCode());
            // Unregistration is queued for the worker: the row only
            // disappears once lego has unregistered the account.
            self::assertSame(200, $this->request('GET', '/api/acme_accounts/'.$accountId)->getStatusCode());
        } finally {
            $this->removeEntity(AcmeAccount::class, $accountId);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testDeleteQueuesUnregistration(): void
    {
        $organization = $this->createOrganization('Delete Files Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $email = 'delete-files-'.bin2hex(random_bytes(4)).'@example.com';

        $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
        $server = $entityManager->getRepository(AcmeServer::class)->findOneBy(['shortcode' => 'letsencrypt-staging']);
        self::assertNotNull($server);
        self::assertSame('acme-staging-v02.api.letsencrypt.org', $server->getDirectoryApi());

        $account = (new AcmeAccount())
            ->setOrganization($entityManager->getRepository(Organization::class)->find($organization['id']))
            ->setKeyType($entityManager->getRepository(AcmeKeyType::class)->findOneBy([]))
            ->setServer($server)
            ->setEmail($email)
            ->setAcceptTos(true);
        $entityManager->persist($account);
        $entityManager->flush();
        $accountId = (int) $account->getId();

        try {
            self::assertSame(204, $this->request('DELETE', '/api/acme_accounts/'.$accountId)->getStatusCode());

            // The PHP container cannot run lego: unregistration
            // (`lego accounts unregister`) is delegated to the Python
            // worker through the acme_accounts_to_unregister queue,
            // which deletes the row only on success.
            $transport = $this->client->getContainer()->get('messenger.transport.acme_accounts_to_unregister');
            $envelopes = $transport->get();
            self::assertCount(1, $envelopes);
            $message = $envelopes[0]->getMessage();
            self::assertInstanceOf(AcmeAccountUnregistrationRequested::class, $message);
            self::assertSame($accountId, $message->accountId);

            // Still present until the worker unregisters it at the CA.
            self::assertSame(200, $this->request('GET', '/api/acme_accounts/'.$accountId)->getStatusCode());
        } finally {
            $this->removeEntity(AcmeAccount::class, $accountId);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testImportQueuesImport(): void
    {
        $organization = $this->createOrganization('Import Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $email = 'import-'.bin2hex(random_bytes(4)).'@example.com';

        $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
        $server = $entityManager->getRepository(AcmeServer::class)->findOneBy(['shortcode' => 'letsencrypt-staging']);
        $keyType = $entityManager->getRepository(AcmeKeyType::class)->findOneBy(['type' => 'EC256']);
        self::assertNotNull($server);
        self::assertNotNull($keyType);
        $server->setStatus(AcmeServer::STATUS_ENABLE);
        $keyType->setStatus(AcmeKeyType::STATUS_ENABLE);
        $entityManager->flush();
        $serverId = (int) $server->getId();
        $keyTypeId = (int) $keyType->getId();
        $entityManager->clear();

        $keyResource = openssl_pkey_new([
            'private_key_type' => \OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        self::assertNotFalse($keyResource);
        self::assertTrue(openssl_pkey_export($keyResource, $privateKey));

        try {
            // An invalid PEM is rejected with a field violation.
            $response = $this->request('POST', '/api/acme_accounts/import', [
                'organization' => $organizationIri,
                'email' => $email,
                'server' => '/api/acme_servers/'.$server->getId(),
                'keyType' => '/api/acme_key_types/'.$keyType->getId(),
                'privateKey' => 'not a pem',
            ]);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
            self::assertContains('privateKey', array_column($this->json($response)['violations'], 'propertyPath'));

            $response = $this->request('POST', '/api/acme_accounts/import', [
                'organization' => $organizationIri,
                'email' => $email,
                'server' => '/api/acme_servers/'.$server->getId(),
                'keyType' => '/api/acme_key_types/'.$keyType->getId(),
                'privateKey' => $privateKey,
            ]);
            self::assertSame(202, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame('import-queued', $this->json($response)['status']);

            $transport = $this->client->getContainer()->get('messenger.transport.acme_accounts_to_import');
            $envelopes = $transport->get();
            self::assertCount(1, $envelopes);
            $message = $envelopes[0]->getMessage();
            self::assertInstanceOf(AcmeAccountImportRequested::class, $message);
            self::assertSame($organization['id'], $message->organizationId);
            self::assertSame($keyType->getId(), $message->keyTypeId);
            self::assertSame($server->getId(), $message->serverId);
            self::assertSame($email, $message->email);
            self::assertSame(trim($privateKey), $message->privateKey);

            // Nothing is persisted at submission time (registration model).
            $response = $this->request('GET', '/api/acme_accounts?organization='.urlencode($organizationIri));
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertNotContains($email, array_column($this->json($response), 'email'));

            // A second import is listed as pending (import) by the reader,
            // without ever exposing the private key.
            $secondEmail = 'import-pending-'.bin2hex(random_bytes(4)).'@example.com';
            $response = $this->request('POST', '/api/acme_accounts/import', [
                'organization' => $organizationIri,
                'email' => $secondEmail,
                'server' => '/api/acme_servers/'.$server->getId(),
                'keyType' => '/api/acme_key_types/'.$keyType->getId(),
                'privateKey' => $privateKey,
            ]);
            self::assertSame(202, $response->getStatusCode(), (string) $response->getContent());

            $pending = $this->client->getContainer()->get(PendingAcmeAccountReader::class)->read();
            $entry = null;
            foreach ($pending as $candidate) {
                if (($candidate['email'] ?? null) === $secondEmail) {
                    $entry = $candidate;
                    break;
                }
            }
            self::assertNotNull($entry);
            self::assertNull($entry['id']);
            self::assertSame('pending', $entry['status']);
            self::assertTrue($entry['pendingImport']);
            self::assertFalse($entry['pendingInQueue']);
            self::assertArrayNotHasKey('privateKey', $entry);
        } finally {
            // Restore the seeded disabled statuses for the other suites.
            $restoreManager = $this->client->getContainer()->get('doctrine')->getManager();
            $restoreManager->clear();
            $restoreManager->getRepository(AcmeServer::class)->find($serverId)?->setStatus(AcmeServer::STATUS_DISABLE);
            $restoreManager->getRepository(AcmeKeyType::class)->find($keyTypeId)?->setStatus(AcmeKeyType::STATUS_DISABLE);
            $restoreManager->flush();
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testRegistrationWithEabOnEabServerQueuesCredentials(): void
    {
        $organization = $this->createOrganization('Eab Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $email = 'eab-'.bin2hex(random_bytes(4)).'@example.com';

        $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
        $server = $entityManager->getRepository(AcmeServer::class)->findOneBy(['shortcode' => 'letsencrypt-staging']);
        $keyType = $entityManager->getRepository(AcmeKeyType::class)->findOneBy(['type' => 'EC256']);
        self::assertNotNull($server);
        self::assertNotNull($keyType);
        $serverId = (int) $server->getId();
        $keyTypeId = (int) $keyType->getId();
        $server->setEab(true);
        $entityManager->flush();
        $entityManager->clear();

        try {
            // Missing HMAC on an EAB-required server: 422 on eabHmac.
            $response = $this->request('POST', '/api/acme_accounts', [
                'email' => $email,
                'organization' => $organizationIri,
                'keyType' => '/api/acme_key_types/'.$keyTypeId,
                'server' => '/api/acme_servers/'.$serverId,
                'acceptTos' => true,
                'eabKid' => 'kid-123',
            ]);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
            self::assertContains('eabHmac', array_column($this->json($response)['violations'], 'propertyPath'));

            $response = $this->request('POST', '/api/acme_accounts', [
                'email' => $email,
                'organization' => $organizationIri,
                'keyType' => '/api/acme_key_types/'.$keyTypeId,
                'server' => '/api/acme_servers/'.$serverId,
                'acceptTos' => true,
                'eabKid' => 'kid-123',
                'eabHmac' => 'hmac-secret-value',
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
            $created = $this->json($response);
            self::assertSame('kid-123', $created['eabKid']);
            self::assertArrayNotHasKey('eabHmac', $created);

            $transport = $this->client->getContainer()->get('messenger.transport.acme_accounts');
            $envelopes = $transport->get();
            self::assertCount(1, $envelopes);
            $message = $envelopes[0]->getMessage();
            self::assertInstanceOf(AcmeAccountRegistrationRequested::class, $message);
            self::assertSame('kid-123', $message->eabKid);
            self::assertSame('hmac-secret-value', $message->eabHmac);
        } finally {
            $restoreManager = $this->client->getContainer()->get('doctrine')->getManager();
            $restoreManager->clear();
            $restoreManager->getRepository(AcmeServer::class)->find($serverId)?->setEab(false);
            $restoreManager->flush();
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testRolloverKeyQueuesRollover(): void
    {
        $organization = $this->createOrganization('Rollover Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];

        $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
        $account = (new AcmeAccount())
            ->setOrganization($entityManager->getRepository(Organization::class)->find($organization['id']))
            ->setKeyType($entityManager->getRepository(AcmeKeyType::class)->findOneBy([]))
            ->setServer($entityManager->getRepository(AcmeServer::class)->findOneBy([]))
            ->setEmail('rollover-'.bin2hex(random_bytes(4)).'@example.com')
            ->setAcceptTos(true)
            ->setStatus(AcmeAccount::STATUS_READY);
        $entityManager->persist($account);
        $entityManager->flush();
        $accountId = (int) $account->getId();

        try {
            $response = $this->request('POST', '/api/acme_accounts/'.$accountId.'/rollover-key');
            self::assertSame(202, $response->getStatusCode(), (string) $response->getContent());
            $queued = $this->json($response);
            self::assertSame('rollover-queued', $queued['status']);
            self::assertSame($accountId, $queued['accountId']);

            $transport = $this->client->getContainer()->get('messenger.transport.acme_accounts_to_rollover');
            $envelopes = $transport->get();
            self::assertCount(1, $envelopes);
            $message = $envelopes[0]->getMessage();
            self::assertInstanceOf(AcmeAccountKeyRolloverRequested::class, $message);
            self::assertSame($accountId, $message->accountId);

            // Pending while the worker rolls the key over.
            $response = $this->request('GET', '/api/acme_accounts/'.$accountId);
            self::assertSame(AcmeAccount::STATUS_PENDING, $this->json($response)['status']);

            // Once a rollover stores a new key, updated_at is exposed.
            $entityManager->clear();
            $persisted = $entityManager->getRepository(AcmeAccount::class)->find($accountId);
            self::assertNotNull($persisted);
            $persisted->setUpdatedAt(new \DateTimeImmutable('2026-12-20T10:00:00+00:00'));
            $entityManager->flush();
            $response = $this->request('GET', '/api/acme_accounts/'.$accountId);
            self::assertSame('2026-12-20T10:00:00+00:00', $this->json($response)['updatedAt']);

            $response = $this->request('POST', '/api/acme_accounts/'.$accountId.'/rollover-key');
            self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());

            $response = $this->request('POST', '/api/acme_accounts/999999/rollover-key');
            self::assertSame(404, $response->getStatusCode());
        } finally {
            $this->removeEntity(AcmeAccount::class, $accountId);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testRecoverQueuesRecovery(): void
    {
        $organization = $this->createOrganization('Recover Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];

        $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
        $account = (new AcmeAccount())
            ->setOrganization($entityManager->getRepository(Organization::class)->find($organization['id']))
            ->setKeyType($entityManager->getRepository(AcmeKeyType::class)->findOneBy([]))
            ->setServer($entityManager->getRepository(AcmeServer::class)->findOneBy([]))
            ->setEmail('recover-'.bin2hex(random_bytes(4)).'@example.com')
            ->setAcceptTos(true)
            ->setStatus(AcmeAccount::STATUS_UNREGISTERED);
        $entityManager->persist($account);
        $entityManager->flush();
        $accountId = (int) $account->getId();

        try {
            $response = $this->request('POST', '/api/acme_accounts/'.$accountId.'/recover');
            self::assertSame(202, $response->getStatusCode(), (string) $response->getContent());
            $queued = $this->json($response);
            self::assertSame('recovery-queued', $queued['status']);
            self::assertSame($accountId, $queued['accountId']);

            $transport = $this->client->getContainer()->get('messenger.transport.acme_accounts_to_recover');
            $envelopes = $transport->get();
            self::assertCount(1, $envelopes);
            $message = $envelopes[0]->getMessage();
            self::assertInstanceOf(AcmeAccountRecoveryRequested::class, $message);
            self::assertSame($accountId, $message->accountId);

            // Pending while the worker recovers the account.
            $response = $this->request('GET', '/api/acme_accounts/'.$accountId);
            self::assertSame(AcmeAccount::STATUS_PENDING, $this->json($response)['status']);

            $response = $this->request('POST', '/api/acme_accounts/'.$accountId.'/recover');
            self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());

            $response = $this->request('POST', '/api/acme_accounts/999999/recover');
            self::assertSame(404, $response->getStatusCode());
        } finally {
            $this->removeEntity(AcmeAccount::class, $accountId);
            $this->request('DELETE', $organizationIri);
        }
    }

    public function testPermanentDeleteOfUnregisteredQueuesFileDeletion(): void
    {
        $organization = $this->createOrganization('Permanent Delete Org '.bin2hex(random_bytes(4)));
        $organizationIri = '/api/organizations/'.$organization['id'];
        $email = 'perm-delete-'.bin2hex(random_bytes(4)).'@example.com';

        $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
        $server = $entityManager->getRepository(AcmeServer::class)->findOneBy(['shortcode' => 'letsencrypt-staging']);
        self::assertNotNull($server);
        $account = (new AcmeAccount())
            ->setOrganization($entityManager->getRepository(Organization::class)->find($organization['id']))
            ->setKeyType($entityManager->getRepository(AcmeKeyType::class)->findOneBy([]))
            ->setServer($server)
            ->setEmail($email)
            ->setAcceptTos(true)
            ->setStatus(AcmeAccount::STATUS_UNREGISTERED);
        $entityManager->persist($account);
        $entityManager->flush();
        $accountId = (int) $account->getId();

        try {
            self::assertSame(204, $this->request('DELETE', '/api/acme_accounts/'.$accountId)->getStatusCode());

            // Permanent deletion goes through the file-deletion queue:
            // the worker removes the lego files, then the row.
            $transport = $this->client->getContainer()->get('messenger.transport.acme_accounts_to_delete');
            $envelopes = $transport->get();
            self::assertCount(1, $envelopes);
            $message = $envelopes[0]->getMessage();
            self::assertInstanceOf(AcmeAccountToDelete::class, $message);
            self::assertSame($accountId, $message->accountId);
            self::assertSame($email, $message->email);
            self::assertSame((int) $server->getId(), $message->serverId);
            self::assertSame('acme-staging-v02.api.letsencrypt.org', $message->directoryApi);

            self::assertSame(200, $this->request('GET', '/api/acme_accounts/'.$accountId)->getStatusCode());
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
        $accountId = $this->persistAcmeAccount((int) $organization['id']);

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

            // An account used by a certificate request cannot be deleted.
            $response = $this->request('DELETE', '/api/acme_accounts/'.$accountId);
            self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame(200, $this->request('GET', '/api/acme_accounts/'.$accountId)->getStatusCode());
        } finally {
            $this->removeEntity(CertificateRequest::class, (int) $requestId);
            $this->removeEntity(AcmeAccount::class, $accountId);
            $this->request('DELETE', '/api/organization_providers/'.$organizationProvider['id']);
            $this->request('DELETE', $organizationIri);
        }
    }

    /**
     * @param array<string, mixed>|null $accountJson
     */
    private function persistAccount(int $organizationId, string $email, string $status, ?array $accountJson, ?string $accountKey): int
    {
        $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
        $account = (new AcmeAccount())
            ->setOrganization($entityManager->getRepository(Organization::class)->find($organizationId))
            ->setKeyType($entityManager->getRepository(AcmeKeyType::class)->findOneBy([]))
            ->setServer($entityManager->getRepository(AcmeServer::class)->findOneBy([]))
            ->setEmail($email)
            ->setAcceptTos(true)
            ->setStatus($status)
            ->setAccountJson($accountJson)
            ->setAccountKey($accountKey);
        self::assertNotNull($account->getKeyType());
        self::assertNotNull($account->getServer());
        $entityManager->persist($account);
        $entityManager->flush();

        return (int) $account->getId();
    }

    /**
     * Parses the stored (uncompressed) entries of a ZIP archive built by
     * ZipWriter, asserting the central directory follows the entries.
     *
     * @return array<string, string>
     */
    private function unzipStored(string $zip): array
    {
        $entries = [];
        $offset = 0;
        while (substr($zip, $offset, 4) === "PK\x03\x04") {
            $header = unpack(
                'vversion/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vnameLen/vextraLen',
                substr($zip, $offset + 4, 26),
            );
            self::assertIsArray($header);
            $name = substr($zip, $offset + 30, $header['nameLen']);
            $entries[$name] = substr(
                $zip,
                $offset + 30 + $header['nameLen'] + $header['extraLen'],
                $header['compressed'],
            );
            $offset += 30 + $header['nameLen'] + $header['extraLen'] + $header['compressed'];
        }
        self::assertSame("PK\x01\x02", substr($zip, $offset, 4), 'Central directory should follow the entries.');

        return $entries;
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
