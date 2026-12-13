<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\AcmeAccount;
use App\Entity\AcmeKeyType;
use App\Entity\AcmeServer;
use App\Entity\Organization;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

abstract class ApiTestCase extends WebTestCase
{
    protected KernelBrowser $client;
    protected ?string $token = null;

    /** Set to false in test classes that exercise unauthenticated access. */
    protected bool $autoAuthenticate = true;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        if ($this->autoAuthenticate) {
            $this->authenticate();
        }
    }

    protected function authenticate(string $email = 'hugues@example.com', string $password = 'changeme'): void
    {
        $this->client->request(
            'POST',
            '/api/login',
            server: [
                'HTTP_ACCEPT' => 'application/json',
                'CONTENT_TYPE' => 'application/json',
            ],
            content: json_encode(['email' => $email, 'password' => $password], \JSON_THROW_ON_ERROR),
        );

        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->token = $this->json($response)['token'];
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    protected function request(string $method, string $uri, ?array $payload = null): Response
    {
        $this->client->request(
            $method,
            $uri,
            server: [
                'HTTP_ACCEPT' => 'application/json',
                'CONTENT_TYPE' => 'application/json',
                ...($this->token ? ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token] : []),
            ],
            content: null === $payload ? null : json_encode($payload, \JSON_THROW_ON_ERROR),
        );

        return $this->client->getResponse();
    }

    /**
     * @return array<mixed>
     */
    protected function json(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    protected function createOrganization(string $name): array
    {
        $response = $this->request('POST', '/api/organizations', ['name' => $name]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return $this->json($response);
    }

    /**
     * Persists an ACME account row directly, as the Python consumer does
     * after processing a queued registration request. Tests needing a
     * certificate request cannot rely on POST /api/acme_accounts anymore:
     * it only queues the form data, without writing to the database.
     */
    protected function persistAcmeAccount(int $organizationId): int
    {
        $entityManager = $this->client->getContainer()->get('doctrine')->getManager();
        $account = (new AcmeAccount())
            ->setOrganization($entityManager->getRepository(Organization::class)->find($organizationId))
            ->setKeyType($entityManager->getRepository(AcmeKeyType::class)->findOneBy([]))
            ->setServer($entityManager->getRepository(AcmeServer::class)->findOneBy([]))
            ->setEmail('persisted-'.bin2hex(random_bytes(4)).'@example.com')
            ->setAcceptTos(true)
            ->setStatus(AcmeAccount::STATUS_READY);
        self::assertNotNull($account->getKeyType());
        self::assertNotNull($account->getServer());
        $entityManager->persist($account);
        $entityManager->flush();

        return (int) $account->getId();
    }

    protected function providerIri(string $code = 'infomaniak'): string
    {
        $response = $this->request('GET', '/api/providers?code='.$code);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $providers = $this->json($response);
        self::assertNotEmpty($providers, sprintf('Provider "%s" not found.', $code));

        return '/api/providers/'.$providers[0]['id'];
    }

    /**
     * @return array<string, mixed>
     */
    protected function createOrganizationProvider(string $organizationIri, string $providerIri): array
    {
        $response = $this->request('POST', '/api/organization_providers', [
            'organization' => $organizationIri,
            'provider' => $providerIri,
            'name' => 'Configuration',
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return $this->json($response);
    }
}
